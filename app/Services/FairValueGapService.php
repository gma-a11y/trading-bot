<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class FairValueGapService
{
    private const MIN_CANDLES = 3;

    /**
     * Detect fair value gaps (price imbalances) from a candle array.
     *
     * Bullish FVG : candle[n-1].high < candle[n+1].low  — gap above n-1, below n+1
     * Bearish FVG : candle[n-1].low  > candle[n+1].high — gap below n-1, above n+1
     *
     * Only unmitigated gaps are returned (current price has not yet filled the gap).
     *
     * @return array|null {
     *   bullish: [{ high: float, low: float, timestamp: mixed }],
     *   bearish: [{ high: float, low: float, timestamp: mixed }],
     * }
     */
    public function analyze(array $candles): ?array
    {
        if (count($candles) < self::MIN_CANDLES) {
            return null;
        }

        $currentClose = end($candles)['close'];

        $bullish = $this->findBullishFvgs($candles, $currentClose);
        $bearish = $this->findBearishFvgs($candles, $currentClose);

        if (! empty($bullish) || ! empty($bearish)) {
            Log::info('[FVG] detected', [
                'bullish' => count($bullish),
                'bearish' => count($bearish),
            ]);
        }

        return [
            'bullish' => $bullish,
            'bearish' => $bearish,
        ];
    }

    // -------------------------------------------------------------------------
    // Bullish FVGs
    // -------------------------------------------------------------------------

    /**
     * candle[n-1].high < candle[n+1].low
     *
     * The gap zone is [ candle[n-1].high, candle[n+1].low ].
     * Mitigated when current close <= gap low (price filled from above).
     */
    private function findBullishFvgs(array $candles, float $currentClose): array
    {
        $gaps  = [];
        $count = count($candles);

        for ($i = 1; $i < $count - 1; $i++) {
            $low  = $candles[$i - 1]['high'];
            $high = $candles[$i + 1]['low'];

            if ($low >= $high) {
                continue;
            }

            // Mitigated: current price has already traded into (or through) the gap
            if ($currentClose <= $low) {
                continue;
            }

            $gaps[] = [
                'high'      => $high,
                'low'       => $low,
                'timestamp' => $candles[$i]['timestamp'] ?? null,
            ];
        }

        return $gaps;
    }

    // -------------------------------------------------------------------------
    // Bearish FVGs
    // -------------------------------------------------------------------------

    /**
     * candle[n-1].low > candle[n+1].high
     *
     * The gap zone is [ candle[n+1].high, candle[n-1].low ].
     * Mitigated when current close >= gap high (price filled from below).
     */
    private function findBearishFvgs(array $candles, float $currentClose): array
    {
        $gaps  = [];
        $count = count($candles);

        for ($i = 1; $i < $count - 1; $i++) {
            $high = $candles[$i - 1]['low'];
            $low  = $candles[$i + 1]['high'];

            if ($high <= $low) {
                continue;
            }

            // Mitigated: current price has already traded into (or through) the gap
            if ($currentClose >= $high) {
                continue;
            }

            $gaps[] = [
                'high'      => $high,
                'low'       => $low,
                'timestamp' => $candles[$i]['timestamp'] ?? null,
            ];
        }

        return $gaps;
    }
}
