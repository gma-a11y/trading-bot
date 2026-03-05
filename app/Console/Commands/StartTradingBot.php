<?php

namespace App\Console\Commands;

use App\Services\BitvavoWebsocketService;
use App\Services\CandleBuilderService;
use App\Services\CandleCacheService;
use App\Services\MarketScannerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class StartTradingBot extends Command
{
    protected $signature = 'bot:start
                            {--markets=BTC-EUR,ETH-EUR,SOL-EUR,XRP-EUR : Comma-separated markets to scan}
                            {--intervals=1m,5m,15m : Comma-separated candle intervals to build}';

    protected $description = 'Start the trading bot WebSocket connection';

    private array $markets = [];
    private CandleBuilderService $candleBuilder;

    public function handle(BitvavoWebsocketService $ws, CandleCacheService $cache, MarketScannerService $scanner): int
    {
        $this->markets = explode(',', $this->option('markets'));
        $intervals     = explode(',', $this->option('intervals'));
        $primaryInterval = $intervals[0];

        // Seed in-memory cache from DB before the WebSocket starts
        $cache->warmUp($this->markets, $intervals);

        $this->candleBuilder = new CandleBuilderService($intervals);
        $this->candleBuilder->onCandleClosed(function (array $candle) use ($cache, $scanner) {
            $market   = $candle['market'];
            $interval = $candle['interval'];

            $this->info(sprintf(
                '[CANDLE CLOSED] %s %s O:%.2f H:%.2f L:%.2f C:%.2f V:%.4f',
                $market, $interval,
                $candle['open'], $candle['high'], $candle['low'], $candle['close'], $candle['volume']
            ));

            $cache->addCandle($market, $interval, $candle);

            $signals = $scanner->scan($market, $interval);

            foreach ($signals as $signal) {
                $this->logSignal($signal);
            }

            if (count($signals) > 0) {
                $this->line('  <fg=white;bg=blue> ' . count($signals) . ' signal(s) saved to DB </>');
            }
        });

        $this->info('[BOT] Starting trading bot');
        $this->info('[BOT] Markets:   ' . implode(', ', $this->markets));
        $this->info('[BOT] Intervals: ' . implode(', ', $intervals));

        pcntl_signal(SIGINT, function () use ($ws) {
            $this->info('[BOT] Shutting down, flushing candles...');
            $this->candleBuilder->flush();
            $ws->disconnect();
        });

        $ws
            ->subscribeTrades($this->markets)
            ->subscribeCandles($this->markets, $primaryInterval)
            ->onMessage(function (array $data) {
                $this->handleMessage($data);
            });

        Log::info('[BOT] Trading bot started', [
            'markets'   => $this->markets,
            'intervals' => $intervals,
        ]);

        $ws->connect();

        return self::SUCCESS;
    }

    private function handleMessage(array $data): void
    {
        $event = $data['event'] ?? null;

        match ($event) {
            'subscribed' => $this->onSubscribed($data),
            'trade'      => $this->onTrade($data),
            'candle'     => $this->onCandle($data),
            'error'      => $this->onError($data),
            default      => null,
        };
    }

    private function onSubscribed(array $data): void
    {
        $channels = collect($data['subscriptions'] ?? [])->pluck('name')->implode(', ');
        $this->info("[WS] Subscribed to: {$channels}");
    }

    private function onTrade(array $data): void
    {
        $market = $data['market'] ?? 'unknown';
        $price  = $data['price'] ?? 0;
        $amount = $data['amount'] ?? 0;
        $side   = $data['side'] ?? '?';

        $this->line("[TRADE] {$market} {$side} @ {$price} (qty: {$amount})");

        $this->candleBuilder->processTrade($data);
    }

    private function onCandle(array $data): void
    {
        $market = $data['market'] ?? 'unknown';
        $candle = $data['candle'][0] ?? null;

        if (! $candle) {
            return;
        }

        [$timestamp, $open, $high, $low, $close, $volume] = $candle;
        $this->line("[CANDLE] {$market} {$data['interval']} O:{$open} H:{$high} L:{$low} C:{$close}");

        $this->candleBuilder->processNativeCandle($data);
    }

    private function onError(array $data): void
    {
        $this->error('[WS ERROR] ' . ($data['message'] ?? json_encode($data)));
        Log::error('[WS] Bitvavo error', $data);
    }

    private function logSignal(array $signal): void
    {
        $color  = $signal['type'] === 'buy' ? 'green' : 'red';
        $type   = strtoupper($signal['type']);
        $setup  = strtoupper($signal['setup']);

        $this->line(sprintf(
            "  <fg={$color};options=bold>>>> SIGNAL %s [%s]</> %s @ %.2f — %s",
            $type, $setup,
            $signal['market'],
            $signal['price'],
            $signal['reason']
        ));
    }

    private function logAnalysis(array $a): void
    {
        $trendColor = match ($a['trend']) {
            'uptrend'   => '<fg=green>',
            'downtrend' => '<fg=red>',
            default     => '<fg=yellow>',
        };

        $flags = implode(' ', array_filter([
            $a['hh'] ? '<fg=green>HH</>' : null,
            $a['hl'] ? '<fg=green>HL</>' : null,
            $a['lh'] ? '<fg=red>LH</>'   : null,
            $a['ll'] ? '<fg=red>LL</>'   : null,
            $a['compression'] ? '<fg=cyan>[COMPRESSION]</>' : null,
        ]));

        $this->line(sprintf(
            "[TREND] %s %s → {$trendColor}%s</> %s",
            $a['market'], $a['interval'], strtoupper($a['trend']), $flags
        ));

        foreach ($a['retests'] as $r) {
            $color = $r['type'] === 'resistance' ? 'red' : 'green';
            $this->line(sprintf(
                "  <fg={$color}>[RETEST %s]</> level %.2f (%.3f%% away)",
                strtoupper($r['type']), $r['level'], $r['distance_pct']
            ));
        }
    }
}
