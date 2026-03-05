<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class VolumeService
{
    private const AVG_PERIOD   = 20;
    private const SPIKE_FACTOR = 2.0;

    private const MIN_CANDLES  = 21; // need AVG_PERIOD + 1 current candle

    /**
     * Compute volume analysis from a candle array.
     *
     * @return array|null {
     *   current:  float,   // volume of the last closed candle
     *   avg:      float,   // rolling average over AVG_PERIOD candles
     *   is_spike: bool,    // current > SPIKE_FACTOR × avg
     * }
     */
    public function analyze(array $candles): ?array
    {
        if (count($candles) < self::MIN_CANDLES) {
            return null;
        }

        $current = end($candles)['volume'];

        // Average over the AVG_PERIOD candles that precede the current one
        $window  = array_slice($candles, -self::MIN_CANDLES, self::AVG_PERIOD);
        $avg     = array_sum(array_column($window, 'volume')) / self::AVG_PERIOD;

        $isSpike = $avg > 0 && $current > self::SPIKE_FACTOR * $avg;

        if ($isSpike) {
            Log::info('[VOLUME] spike', [
                'current' => round($current, 4),
                'avg'     => round($avg, 4),
                'ratio'   => round($current / $avg, 2),
            ]);
        }

        return [
            'current'  => $current,
            'avg'      => $avg,
            'is_spike' => $isSpike,
        ];
    }
}
