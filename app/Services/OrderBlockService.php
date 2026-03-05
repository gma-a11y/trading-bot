<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class OrderBlockService
{
    /**
     * Candles to look back when detecting a local high/low for BOS confirmation.
     */
    private const BOS_LOOKBACK  = 10;

    /**
     * Minimum candle body as a fraction of its range to qualify as a valid OB candle.
     * Filters out doji candles.
     */
    private const MIN_BODY_RATIO = 0.3;

    private const MIN_CANDLES = 20;

    /**
     * Detect orderblocks from a candle array.
     *
     * Bullish OB: last bearish candle before a strong bullish BOS move.
     * Bearish OB: last bullish candle before a strong bearish BOS move.
     *
     * @return array|null {
     *   bullish: [{ high: float, low: float, timestamp: mixed, bos_level: float }],
     *   bearish: [{ high: float, low: float, timestamp: mixed, bos_level: float }],
     * }
     */
    public function analyze(array $candles): ?array
    {
        if (count($candles) < self::MIN_CANDLES) {
            return null;
        }

        $currentClose = end($candles)['close'];

        $bullish = $this->findBullishOrderblocks($candles, $currentClose);
        $bearish = $this->findBearishOrderblocks($candles, $currentClose);

        if (! empty($bullish) || ! empty($bearish)) {
            Log::info('[ORDERBLOCK] detected', [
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
    // Bullish orderblocks
    // -------------------------------------------------------------------------

    /**
     * Scan forward; when a candle closes above the highest high of the previous
     * BOS_LOOKBACK candles (bullish BOS), look back for the last valid bearish
     * candle before that move — that is the bullish orderblock.
     *
     * Filter out OBs already mitigated (current close < OB low).
     */
    private function findBullishOrderblocks(array $candles, float $currentClose): array
    {
        $orderblocks = [];
        $seen        = [];  // deduplicate by OB candle index
        $count       = count($candles);

        for ($i = self::BOS_LOOKBACK; $i < $count; $i++) {
            $recentHighs = array_column(array_slice($candles, $i - self::BOS_LOOKBACK, self::BOS_LOOKBACK), 'high');
            $localHigh   = max($recentHighs);

            // Bullish BOS: current candle closes above the local high
            if ($candles[$i]['close'] <= $localHigh) {
                continue;
            }

            // Look back for the last bearish candle before this BOS
            for ($j = $i - 1; $j >= 0; $j--) {
                if (isset($seen[$j])) {
                    break;
                }

                if ($this->isBearish($candles[$j])) {
                    // Skip if already mitigated (price traded below OB low)
                    if ($currentClose < $candles[$j]['low']) {
                        break;
                    }

                    $seen[$j]      = true;
                    $orderblocks[] = [
                        'high'      => $candles[$j]['high'],
                        'low'       => $candles[$j]['low'],
                        'timestamp' => $candles[$j]['timestamp'] ?? null,
                        'bos_level' => $localHigh,
                    ];
                    break;
                }
            }
        }

        return array_values($orderblocks);
    }

    // -------------------------------------------------------------------------
    // Bearish orderblocks
    // -------------------------------------------------------------------------

    /**
     * Scan forward; when a candle closes below the lowest low of the previous
     * BOS_LOOKBACK candles (bearish BOS), look back for the last valid bullish
     * candle before that move — that is the bearish orderblock.
     *
     * Filter out OBs already mitigated (current close > OB high).
     */
    private function findBearishOrderblocks(array $candles, float $currentClose): array
    {
        $orderblocks = [];
        $seen        = [];
        $count       = count($candles);

        for ($i = self::BOS_LOOKBACK; $i < $count; $i++) {
            $recentLows = array_column(array_slice($candles, $i - self::BOS_LOOKBACK, self::BOS_LOOKBACK), 'low');
            $localLow   = min($recentLows);

            // Bearish BOS: current candle closes below the local low
            if ($candles[$i]['close'] >= $localLow) {
                continue;
            }

            // Look back for the last bullish candle before this BOS
            for ($j = $i - 1; $j >= 0; $j--) {
                if (isset($seen[$j])) {
                    break;
                }

                if ($this->isBullish($candles[$j])) {
                    // Skip if already mitigated (price traded above OB high)
                    if ($currentClose > $candles[$j]['high']) {
                        break;
                    }

                    $seen[$j]      = true;
                    $orderblocks[] = [
                        'high'      => $candles[$j]['high'],
                        'low'       => $candles[$j]['low'],
                        'timestamp' => $candles[$j]['timestamp'] ?? null,
                        'bos_level' => $localLow,
                    ];
                    break;
                }
            }
        }

        return array_values($orderblocks);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function isBullish(array $candle): bool
    {
        $body  = $candle['close'] - $candle['open'];
        $range = $candle['high'] - $candle['low'];

        return $body > 0 && $range > 0 && ($body / $range) >= self::MIN_BODY_RATIO;
    }

    private function isBearish(array $candle): bool
    {
        $body  = $candle['open'] - $candle['close'];
        $range = $candle['high'] - $candle['low'];

        return $body > 0 && $range > 0 && ($body / $range) >= self::MIN_BODY_RATIO;
    }
}
