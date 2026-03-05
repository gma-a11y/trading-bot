<?php

namespace App\Services;

use App\Models\Candle;
use Illuminate\Support\Facades\Log;

class PriceActionService
{
    private const SWING_LOOKBACK      = 3;   // candles each side to confirm a swing point
    private const MIN_CANDLES         = 10;  // minimum to run analysis
    private const MAX_CANDLES         = 100; // how many candles to load from DB
    private const COMPRESSION_RECENT  = 5;   // recent candles to measure compression
    private const COMPRESSION_BASE    = 20;  // baseline candles for average range
    private const RETEST_TOLERANCE    = 0.005; // 0.5% proximity to level = retest

    /**
     * Run full price action analysis for a market/interval.
     * Returns null when there are not enough candles yet.
     */
    public function analyze(string $market, string $interval): ?array
    {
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

        if (count($candles) < self::MIN_CANDLES) {
            Log::debug("[PA] Not enough candles for {$market} {$interval}: " . count($candles));
            return null;
        }

        $swingHighs  = $this->detectSwingHighs($candles);
        $swingLows   = $this->detectSwingLows($candles);
        $trend       = $this->classifyTrend($swingHighs, $swingLows);
        $compression = $this->detectCompression($candles);
        $currentClose = end($candles)['close'];
        $retests     = $this->detectRetests($currentClose, $swingHighs, $swingLows);

        $result = [
            'market'      => $market,
            'interval'    => $interval,
            'trend'       => $trend['direction'],
            'hh'          => $trend['hh'],
            'hl'          => $trend['hl'],
            'lh'          => $trend['lh'],
            'll'          => $trend['ll'],
            'swing_highs' => array_slice($swingHighs, -5), // last 5
            'swing_lows'  => array_slice($swingLows, -5),
            'compression' => $compression,
            'retests'     => $retests,
            'close'       => $currentClose,
        ];

        Log::info("[PA] {$market} {$interval}", [
            'trend'       => $result['trend'],
            'compression' => $compression ? 'yes' : 'no',
            'retests'     => count($retests),
        ]);

        return $result;
    }

    // -------------------------------------------------------------------------
    // Swing detection
    // -------------------------------------------------------------------------

    /**
     * Detect swing highs: a candle whose high is strictly greater than
     * SWING_LOOKBACK candles on both sides.
     *
     * @return array  [['price' => float, 'timestamp' => mixed], ...]
     */
    private function detectSwingHighs(array $candles): array
    {
        $swings  = [];
        $n       = self::SWING_LOOKBACK;
        $count   = count($candles);

        for ($i = $n; $i < $count - $n; $i++) {
            $high = $candles[$i]['high'];

            for ($j = $i - $n; $j <= $i + $n; $j++) {
                if ($j === $i) {
                    continue;
                }
                if ($candles[$j]['high'] >= $high) {
                    goto nextHigh;
                }
            }

            $swings[] = [
                'price'     => $high,
                'timestamp' => $candles[$i]['timestamp'],
            ];

            nextHigh:
        }

        return $swings;
    }

    /**
     * Detect swing lows: a candle whose low is strictly less than
     * SWING_LOOKBACK candles on both sides.
     */
    private function detectSwingLows(array $candles): array
    {
        $swings = [];
        $n      = self::SWING_LOOKBACK;
        $count  = count($candles);

        for ($i = $n; $i < $count - $n; $i++) {
            $low = $candles[$i]['low'];

            for ($j = $i - $n; $j <= $i + $n; $j++) {
                if ($j === $i) {
                    continue;
                }
                if ($candles[$j]['low'] <= $low) {
                    goto nextLow;
                }
            }

            $swings[] = [
                'price'     => $low,
                'timestamp' => $candles[$i]['timestamp'],
            ];

            nextLow:
        }

        return $swings;
    }

    // -------------------------------------------------------------------------
    // Trend classification
    // -------------------------------------------------------------------------

    private function classifyTrend(array $swingHighs, array $swingLows): array
    {
        $base = ['direction' => 'sideways', 'hh' => false, 'hl' => false, 'lh' => false, 'll' => false];

        if (count($swingHighs) < 2 || count($swingLows) < 2) {
            return array_merge($base, ['direction' => 'insufficient_data']);
        }

        $lastHigh = end($swingHighs)['price'];
        $prevHigh = $swingHighs[count($swingHighs) - 2]['price'];
        $lastLow  = end($swingLows)['price'];
        $prevLow  = $swingLows[count($swingLows) - 2]['price'];

        $hh = $lastHigh > $prevHigh;
        $hl = $lastLow  > $prevLow;
        $lh = $lastHigh < $prevHigh;
        $ll = $lastLow  < $prevLow;

        $direction = match (true) {
            $hh && $hl   => 'uptrend',
            $lh && $ll   => 'downtrend',
            default      => 'sideways',
        };

        return compact('direction', 'hh', 'hl', 'lh', 'll');
    }

    // -------------------------------------------------------------------------
    // Compression detection
    // -------------------------------------------------------------------------

    /**
     * Compression = recent average candle range is less than 50% of baseline average.
     */
    private function detectCompression(array $candles): bool
    {
        $recent   = self::COMPRESSION_RECENT;
        $base     = self::COMPRESSION_BASE;
        $required = $recent + $base;

        if (count($candles) < $required) {
            return false;
        }

        $recentCandles   = array_slice($candles, -$recent);
        $baselineCandles = array_slice($candles, -$required, $base);

        $recentAvg   = $this->avgRange($recentCandles);
        $baselineAvg = $this->avgRange($baselineCandles);

        return $baselineAvg > 0 && ($recentAvg / $baselineAvg) < 0.5;
    }

    private function avgRange(array $candles): float
    {
        if (empty($candles)) {
            return 0.0;
        }
        $total = array_sum(array_map(fn ($c) => $c['high'] - $c['low'], $candles));
        return $total / count($candles);
    }

    // -------------------------------------------------------------------------
    // Level retest detection
    // -------------------------------------------------------------------------

    /**
     * A retest occurs when the current close is within RETEST_TOLERANCE of
     * a previous swing high or low.
     *
     * @return array  [['type' => 'resistance'|'support', 'level' => float, 'distance_pct' => float], ...]
     */
    private function detectRetests(float $currentClose, array $swingHighs, array $swingLows): array
    {
        $retests   = [];
        $tolerance = self::RETEST_TOLERANCE;

        foreach ($swingHighs as $swing) {
            $level = $swing['price'];
            $dist  = abs($currentClose - $level) / $level;
            if ($dist <= $tolerance) {
                $retests[] = [
                    'type'         => 'resistance',
                    'level'        => $level,
                    'distance_pct' => round($dist * 100, 3),
                    'timestamp'    => $swing['timestamp'],
                ];
            }
        }

        foreach ($swingLows as $swing) {
            $level = $swing['price'];
            $dist  = abs($currentClose - $level) / $level;
            if ($dist <= $tolerance) {
                $retests[] = [
                    'type'         => 'support',
                    'level'        => $level,
                    'distance_pct' => round($dist * 100, 3),
                    'timestamp'    => $swing['timestamp'],
                ];
            }
        }

        return $retests;
    }
}
