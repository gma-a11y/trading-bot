<?php

namespace App\Services;

use App\Models\Candle;
use Illuminate\Support\Facades\Log;

class CandleCacheService
{
    private const MAX_CANDLES = 200;

    /**
     * stateCache[market][interval] = MarketState
     *
     * MarketState shape:
     * [
     *   'candles'      => array,   // rolling array of up to 200 closed candles
     *   'structure'    => null,    // filled by MarketStructureService
     *   'liquidity'    => null,    // filled by LiquidityService
     *   'orderblocks'  => null,    // filled by OrderBlockService
     *   'fairValueGaps'=> null,    // filled by FairValueGapService
     *   'volume'       => null,    // filled by VolumeService
     *   'lastSignal'   => null,    // filled by StrategyService
     * ]
     */
    private array $stateCache = [];

    /**
     * Seed the cache from the database on startup.
     */
    public function warmUp(array $markets, array $intervals): void
    {
        foreach ($markets as $market) {
            foreach ($intervals as $interval) {
                $candles = Candle::where('market', $market)
                    ->where('interval', $interval)
                    ->orderBy('timestamp', 'desc')
                    ->limit(self::MAX_CANDLES)
                    ->get()
                    ->reverse()
                    ->values()
                    ->map(fn ($c) => [
                        'open'      => (float) $c->open,
                        'high'      => (float) $c->high,
                        'low'       => (float) $c->low,
                        'close'     => (float) $c->close,
                        'volume'    => (float) $c->volume,
                        'timestamp' => $c->timestamp,
                    ])
                    ->all();

                $this->stateCache[$market][$interval] = $this->emptyState($candles);

                Log::info('[CACHE] Warmed up', [
                    'market'   => $market,
                    'interval' => $interval,
                    'candles'  => count($candles),
                ]);
            }
        }
    }

    /**
     * Append a closed candle to the cache, trimming to MAX_CANDLES.
     */
    public function addCandle(string $market, string $interval, array $candle): void
    {
        $this->ensureState($market, $interval);

        $this->stateCache[$market][$interval]['candles'][] = [
            'open'      => $candle['open'],
            'high'      => $candle['high'],
            'low'       => $candle['low'],
            'close'     => $candle['close'],
            'volume'    => $candle['volume'],
            'timestamp' => $candle['timestamp'] ?? null,
        ];

        if (count($this->stateCache[$market][$interval]['candles']) > self::MAX_CANDLES) {
            array_shift($this->stateCache[$market][$interval]['candles']);
        }
    }

    /**
     * Get the cached candles for a market/interval.
     *
     * @return array[]
     */
    public function getCandles(string $market, string $interval): array
    {
        $this->ensureState($market, $interval);

        return $this->stateCache[$market][$interval]['candles'];
    }

    /**
     * Get the full MarketState for a market/interval.
     */
    public function getState(string $market, string $interval): array
    {
        $this->ensureState($market, $interval);

        return $this->stateCache[$market][$interval];
    }

    /**
     * Update a single field in the MarketState.
     * Use this in downstream services (MarketStructureService, etc.)
     *
     * @param  string  $key   One of: structure, liquidity, orderblocks, fairValueGaps, volume, lastSignal
     */
    public function updateState(string $market, string $interval, string $key, mixed $value): void
    {
        $this->ensureState($market, $interval);

        $this->stateCache[$market][$interval][$key] = $value;
    }

    /**
     * Check if cache has enough candles for analysis.
     */
    public function hasEnoughCandles(string $market, string $interval, int $minimum = 10): bool
    {
        return count($this->getCandles($market, $interval)) >= $minimum;
    }

    private function ensureState(string $market, string $interval): void
    {
        if (! isset($this->stateCache[$market][$interval])) {
            $this->stateCache[$market][$interval] = $this->emptyState();
        }
    }

    private function emptyState(array $candles = []): array
    {
        return [
            'candles'       => $candles,
            'structure'     => null,
            'liquidity'     => null,
            'orderblocks'   => null,
            'fairValueGaps' => null,
            'volume'        => null,
            'lastSignal'    => null,
        ];
    }
}
