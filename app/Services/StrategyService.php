<?php

namespace App\Services;

use App\Models\Signal;
use Illuminate\Support\Facades\Log;

class StrategyService
{
    /**
     * Evaluate a price action analysis result and return any generated signals.
     *
     * Each signal: ['market', 'type' (buy|sell), 'price', 'reason', 'setup']
     *
     * @param  array  $analysis  Result from PriceActionService::analyze()
     * @return array  Zero or more signals
     */
    public function evaluate(array $analysis): array
    {
        $signals = [];

        $signals = array_merge($signals, $this->checkTrendRetest($analysis));
        $signals = array_merge($signals, $this->checkCompressionBreakout($analysis));

        foreach ($signals as $signal) {
            Log::info('[SIGNAL] Generated', [
                'market' => $signal['market'],
                'type'   => $signal['type'],
                'price'  => $signal['price'],
                'setup'  => $signal['setup'],
                'reason' => $signal['reason'],
            ]);
        }

        return $signals;
    }

    // -------------------------------------------------------------------------
    // Setup 1: Trend + level retest
    // -------------------------------------------------------------------------

    /**
     * BUY  — uptrend confirmed (HH+HL) AND price retesting a support level
     * SELL — downtrend confirmed (LH+LL) AND price retesting a resistance level
     */
    private function checkTrendRetest(array $a): array
    {
        $signals  = [];
        $retests  = $a['retests'];
        $trend    = $a['trend'];
        $price    = $a['close'];

        $supportRetests    = array_filter($retests, fn ($r) => $r['type'] === 'support');
        $resistanceRetests = array_filter($retests, fn ($r) => $r['type'] === 'resistance');

        if ($trend === 'uptrend' && ! empty($supportRetests)) {
            $retest  = reset($supportRetests);
            $signals[] = $this->makeSignal(
                $a,
                'buy',
                $price,
                'trend_retest',
                sprintf(
                    'Uptrend (HH+HL) + support retest @ %.2f (%.3f%% away)',
                    $retest['level'],
                    $retest['distance_pct']
                )
            );
        }

        if ($trend === 'downtrend' && ! empty($resistanceRetests)) {
            $retest  = reset($resistanceRetests);
            $signals[] = $this->makeSignal(
                $a,
                'sell',
                $price,
                'trend_retest',
                sprintf(
                    'Downtrend (LH+LL) + resistance retest @ %.2f (%.3f%% away)',
                    $retest['level'],
                    $retest['distance_pct']
                )
            );
        }

        return $signals;
    }

    // -------------------------------------------------------------------------
    // Setup 2: Compression breakout
    // -------------------------------------------------------------------------

    /**
     * BUY  — compression detected AND trend is uptrend (breakout up expected)
     * SELL — compression detected AND trend is downtrend (breakdown expected)
     *
     * Sideways compression is skipped — we wait for trend confirmation first.
     */
    private function checkCompressionBreakout(array $a): array
    {
        if (! $a['compression']) {
            return [];
        }

        $signals = [];
        $price   = $a['close'];

        if ($a['trend'] === 'uptrend') {
            $signals[] = $this->makeSignal(
                $a,
                'buy',
                $price,
                'compression_breakout',
                'Uptrend + price compression → breakout candidate'
            );
        }

        if ($a['trend'] === 'downtrend') {
            $signals[] = $this->makeSignal(
                $a,
                'sell',
                $price,
                'compression_breakout',
                'Downtrend + price compression → breakdown candidate'
            );
        }

        return $signals;
    }

    // -------------------------------------------------------------------------
    // Persistence
    // -------------------------------------------------------------------------

    /**
     * Save signals to the database, skipping duplicates.
     *
     * A signal is considered a duplicate when the same market+interval+type+setup
     * already exists within 3× the candle interval. This prevents flooding the
     * signals table when the same setup fires on consecutive candles.
     *
     * @return int  Number of signals actually saved
     */
    public function saveSignals(array $signals): int
    {
        $saved = 0;

        foreach ($signals as $signal) {
            if ($this->isDuplicate($signal)) {
                Log::debug('[SIGNAL] Skipped duplicate', [
                    'market' => $signal['market'],
                    'type'   => $signal['type'],
                    'setup'  => $signal['setup'],
                ]);
                continue;
            }

            try {
                Signal::create([
                    'market'    => $signal['market'],
                    'interval'  => $signal['interval'],
                    'type'      => $signal['type'],
                    'setup'     => $signal['setup'],
                    'price'     => $signal['price'],
                    'reason'    => $signal['reason'],
                    'timestamp' => $signal['timestamp'],
                ]);
                $saved++;
            } catch (\Throwable $e) {
                Log::error('[SIGNAL] Failed to save', [
                    'market' => $signal['market'],
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        return $saved;
    }

    private function isDuplicate(array $signal): bool
    {
        $intervalSeconds = $this->intervalToSeconds($signal['interval'] ?? '1m');
        $cooldownSeconds = $intervalSeconds * 3;
        $since           = now()->subSeconds($cooldownSeconds);

        return Signal::where('market', $signal['market'])
            ->where('interval', $signal['interval'])
            ->where('type', $signal['type'])
            ->where('setup', $signal['setup'])
            ->where('timestamp', '>=', $since)
            ->exists();
    }

    private function intervalToSeconds(string $interval): int
    {
        return match ($interval) {
            '1m'  => 60,
            '5m'  => 300,
            '15m' => 900,
            '1h'  => 3600,
            '4h'  => 14400,
            '1d'  => 86400,
            default => 60,
        };
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeSignal(array $analysis, string $type, float $price, string $setup, string $reason): array
    {
        return [
            'market'    => $analysis['market'],
            'interval'  => $analysis['interval'],
            'type'      => $type,
            'price'     => $price,
            'setup'     => $setup,
            'reason'    => "[{$analysis['interval']}] {$reason}",
            'timestamp' => now(),
        ];
    }
}
