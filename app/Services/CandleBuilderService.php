<?php

namespace App\Services;

use App\Models\Candle;
use Illuminate\Support\Facades\Log;

class CandleBuilderService
{
    // interval name => seconds
    private const INTERVALS = [
        '1m'  => 60,
        '5m'  => 300,
        '15m' => 900,
        '1h'  => 3600,
        '4h'  => 14400,
        '1d'  => 86400,
    ];

    // $buffer[$market][$interval][$bucketTs] = [open, high, low, close, volume]
    private array $buffer = [];

    // Callbacks called when a candle is completed: fn(string $market, string $interval, array $candle)
    private array $onCandleClosedHandlers = [];

    private array $intervals;

    public function __construct(array $intervals = ['1m', '5m', '15m'])
    {
        foreach ($intervals as $interval) {
            if (! isset(self::INTERVALS[$interval])) {
                throw new \InvalidArgumentException("Unsupported interval: {$interval}");
            }
        }
        $this->intervals = $intervals;
    }

    public function onCandleClosed(callable $handler): static
    {
        $this->onCandleClosedHandlers[] = $handler;
        return $this;
    }

    /**
     * Process a raw trade event from Bitvavo WebSocket.
     * Format: { market, price, amount, timestamp (ms), side }
     */
    public function processTrade(array $trade): void
    {
        $market    = $trade['market'] ?? null;
        $price     = isset($trade['price']) ? (float) $trade['price'] : null;
        $amount    = isset($trade['amount']) ? (float) $trade['amount'] : null;
        $timestampMs = $trade['timestamp'] ?? null;

        if (! $market || $price === null || $amount === null || $timestampMs === null) {
            Log::warning('[CANDLE] Incomplete trade data', $trade);
            return;
        }

        foreach ($this->intervals as $interval) {
            $this->updateBuffer($market, $interval, $timestampMs, $price, $amount);
        }
    }

    /**
     * Process a native Bitvavo candle event (already aggregated by exchange).
     * Format: { event: candle, market, interval, candle: [[timestamp, open, high, low, close, volume]] }
     * These are saved directly to DB without going through the buffer.
     */
    public function processNativeCandle(array $data): void
    {
        $market   = $data['market'] ?? null;
        $interval = $data['interval'] ?? null;
        $candle   = $data['candle'][0] ?? null;

        if (! $market || ! $interval || ! $candle) {
            return;
        }

        [$timestampMs, $open, $high, $low, $close, $volume] = $candle;

        $this->upsertCandle($market, $interval, (int) $timestampMs, [
            'open'   => (float) $open,
            'high'   => (float) $high,
            'low'    => (float) $low,
            'close'  => (float) $close,
            'volume' => (float) $volume,
        ]);
    }

    /**
     * Flush all in-progress candles to DB (call on shutdown or periodically).
     */
    public function flush(): void
    {
        foreach ($this->buffer as $market => $intervalBuckets) {
            foreach ($intervalBuckets as $interval => $buckets) {
                foreach ($buckets as $bucketTs => $candle) {
                    $this->upsertCandle($market, $interval, $bucketTs, $candle);
                }
            }
        }
    }

    private function updateBuffer(string $market, string $interval, int $timestampMs, float $price, float $amount): void
    {
        $bucketTs  = $this->getBucketTimestamp($timestampMs, $interval);
        $bucketKey = "{$market}.{$interval}";

        // Check if we moved to a new candle bucket → previous one is complete
        $previousBucketTs = $this->buffer[$market][$interval] ?? null
            ? array_key_first($this->buffer[$market][$interval])
            : null;

        if ($previousBucketTs !== null && $previousBucketTs !== $bucketTs) {
            $completedCandle = $this->buffer[$market][$interval][$previousBucketTs];
            $this->upsertCandle($market, $interval, $previousBucketTs, $completedCandle);
            $this->fireCandleClosed($market, $interval, $completedCandle, $previousBucketTs);
            unset($this->buffer[$market][$interval][$previousBucketTs]);

            Log::debug("[CANDLE] Closed {$market} {$interval}", [
                'ts'     => date('Y-m-d H:i:s', (int) ($previousBucketTs / 1000)),
                'open'   => $completedCandle['open'],
                'close'  => $completedCandle['close'],
                'volume' => $completedCandle['volume'],
            ]);
        }

        if (! isset($this->buffer[$market][$interval][$bucketTs])) {
            $this->buffer[$market][$interval][$bucketTs] = [
                'open'   => $price,
                'high'   => $price,
                'low'    => $price,
                'close'  => $price,
                'volume' => 0.0,
            ];
        }

        $buf = &$this->buffer[$market][$interval][$bucketTs];
        $buf['high']    = max($buf['high'], $price);
        $buf['low']     = min($buf['low'], $price);
        $buf['close']   = $price;
        $buf['volume'] += $amount;
    }

    private function getBucketTimestamp(int $timestampMs, string $interval): int
    {
        $intervalMs = self::INTERVALS[$interval] * 1000;
        return (int) (floor($timestampMs / $intervalMs) * $intervalMs);
    }

    private function upsertCandle(string $market, string $interval, int $bucketTs, array $candle): void
    {
        try {
            Candle::upsert(
                [[
                    'market'    => $market,
                    'interval'  => $interval,
                    'timestamp' => date('Y-m-d H:i:s', (int) ($bucketTs / 1000)),
                    'open'      => $candle['open'],
                    'high'      => $candle['high'],
                    'low'       => $candle['low'],
                    'close'     => $candle['close'],
                    'volume'    => $candle['volume'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['market', 'interval', 'timestamp'],
                ['open', 'high', 'low', 'close', 'volume', 'updated_at']
            );
        } catch (\Throwable $e) {
            Log::error('[CANDLE] Failed to upsert candle', [
                'market'   => $market,
                'interval' => $interval,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    private function fireCandleClosed(string $market, string $interval, array $candle, int $bucketTs): void
    {
        $payload = array_merge($candle, [
            'market'    => $market,
            'interval'  => $interval,
            'timestamp' => $bucketTs,
        ]);

        foreach ($this->onCandleClosedHandlers as $handler) {
            $handler($payload);
        }
    }

    public function getBuffer(): array
    {
        return $this->buffer;
    }
}
