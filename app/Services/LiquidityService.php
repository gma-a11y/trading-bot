<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class LiquidityService
{
    /**
     * Highs/lows within this % of each other are considered a cluster (equal level).
     */
    private const CLUSTER_TOLERANCE = 0.002; // 0.2 %

    /**
     * How many recent candles to scan for sweeps.
     */
    private const SWEEP_LOOKBACK = 10;

    private const MIN_CANDLES = 10;

    public function __construct(private readonly MarketStructureService $structure) {}

    /**
     * Detect liquidity pools (equal highs / equal lows) and sweeps.
     *
     * @return array|null {
     *   pools:  [{ type: 'high'|'low', level: float, count: int, timestamps: [] }],
     *   sweeps: [{ type: 'above'|'below', level: float, timestamp: mixed }],
     * }
     */
    public function analyze(array $candles): ?array
    {
        if (count($candles) < self::MIN_CANDLES) {
            return null;
        }

        $swingHighs = $this->structure->detectSwingHighs($candles);
        $swingLows  = $this->structure->detectSwingLows($candles);

        $pools  = array_merge(
            $this->clusterLevels($swingHighs, 'high'),
            $this->clusterLevels($swingLows, 'low'),
        );

        $sweeps = $this->detectSweeps($candles, $pools);

        if (! empty($sweeps)) {
            foreach ($sweeps as $sweep) {
                Log::info('[LIQUIDITY] sweep', [
                    'type'  => $sweep['type'],
                    'level' => $sweep['level'],
                ]);
            }
        }

        return [
            'pools'  => $pools,
            'sweeps' => $sweeps,
        ];
    }

    // -------------------------------------------------------------------------
    // Cluster detection — equal highs / equal lows
    // -------------------------------------------------------------------------

    /**
     * Group swing points that fall within CLUSTER_TOLERANCE of each other.
     * A cluster of 2 or more = liquidity pool.
     *
     * @param  array   $swings  [['price'=>float,'timestamp'=>mixed],...]
     * @param  string  $type    'high'|'low'
     */
    private function clusterLevels(array $swings, string $type): array
    {
        if (count($swings) < 2) {
            return [];
        }

        $pools     = [];
        $used      = array_fill(0, count($swings), false);
        $tolerance = self::CLUSTER_TOLERANCE;

        for ($i = 0; $i < count($swings); $i++) {
            if ($used[$i]) {
                continue;
            }

            $cluster     = [$swings[$i]];
            $clusterSum  = $swings[$i]['price'];
            $used[$i]    = true;

            for ($j = $i + 1; $j < count($swings); $j++) {
                if ($used[$j]) {
                    continue;
                }

                $refPrice = $clusterSum / count($cluster);
                $dist     = abs($swings[$j]['price'] - $refPrice) / $refPrice;

                if ($dist <= $tolerance) {
                    $cluster[]   = $swings[$j];
                    $clusterSum += $swings[$j]['price'];
                    $used[$j]    = true;
                }
            }

            if (count($cluster) >= 2) {
                $level = $clusterSum / count($cluster);

                $pools[] = [
                    'type'       => $type,
                    'level'      => round($level, 8),
                    'count'      => count($cluster),
                    'timestamps' => array_column($cluster, 'timestamp'),
                ];
            }
        }

        return $pools;
    }

    // -------------------------------------------------------------------------
    // Sweep detection
    // -------------------------------------------------------------------------

    /**
     * A sweep occurs when a recent candle's wick pierces a pool level
     * but the candle closes back on the opposite side.
     *
     * Sweep above equal highs (bearish sweep):
     *   candle high > pool level  AND  candle close < pool level
     *
     * Sweep below equal lows (bullish sweep):
     *   candle low < pool level  AND  candle close > pool level
     */
    private function detectSweeps(array $candles, array $pools): array
    {
        if (empty($pools)) {
            return [];
        }

        $recent  = array_slice($candles, -self::SWEEP_LOOKBACK);
        $sweeps  = [];

        foreach ($recent as $candle) {
            foreach ($pools as $pool) {
                $level = $pool['level'];

                if ($pool['type'] === 'high'
                    && $candle['high'] > $level
                    && $candle['close'] < $level
                ) {
                    $sweeps[] = [
                        'type'      => 'above',
                        'level'     => $level,
                        'timestamp' => $candle['timestamp'] ?? null,
                    ];
                }

                if ($pool['type'] === 'low'
                    && $candle['low'] < $level
                    && $candle['close'] > $level
                ) {
                    $sweeps[] = [
                        'type'      => 'below',
                        'level'     => $level,
                        'timestamp' => $candle['timestamp'] ?? null,
                    ];
                }
            }
        }

        return $sweeps;
    }
}
