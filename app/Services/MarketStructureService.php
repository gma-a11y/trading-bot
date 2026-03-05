<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class MarketStructureService
{
    private const SWING_LOOKBACK = 3; // candles each side to confirm a swing point
    private const MIN_CANDLES    = 10;

    /**
     * Analyse market structure from an in-memory candle array.
     *
     * Returns null when there are not enough candles.
     *
     * @return array|null {
     *   trend:        'bullish'|'bearish'|'neutral',
     *   hh:           bool,
     *   hl:           bool,
     *   lh:           bool,
     *   ll:           bool,
     *   bos:          array|null  { direction: 'up'|'down', level: float, timestamp: mixed },
     *   choch:        array|null  { direction: 'up'|'down', level: float, timestamp: mixed },
     *   swing_highs:  array,
     *   swing_lows:   array,
     * }
     */
    public function analyze(array $candles): ?array
    {
        if (count($candles) < self::MIN_CANDLES) {
            return null;
        }

        $swingHighs = $this->detectSwingHighs($candles);
        $swingLows  = $this->detectSwingLows($candles);

        $structure  = $this->classifyTrend($swingHighs, $swingLows);
        $lastCandle = end($candles);

        $bos   = $this->detectBos($lastCandle, $structure['trend'], $swingHighs, $swingLows);
        $choch = $this->detectChoch($lastCandle, $structure['trend'], $swingHighs, $swingLows);

        $result = array_merge($structure, [
            'bos'         => $bos,
            'choch'       => $choch,
            'swing_highs' => array_slice($swingHighs, -5),
            'swing_lows'  => array_slice($swingLows, -5),
        ]);

        Log::info('[STRUCTURE]', [
            'trend' => $result['trend'],
            'bos'   => $bos   ? $bos['direction']   : null,
            'choch' => $choch ? $choch['direction']  : null,
        ]);

        return $result;
    }

    // -------------------------------------------------------------------------
    // Swing detection
    // -------------------------------------------------------------------------

    /**
     * @return array  [['price' => float, 'timestamp' => mixed], ...]
     */
    public function detectSwingHighs(array $candles): array
    {
        $swings = [];
        $n      = self::SWING_LOOKBACK;
        $count  = count($candles);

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

            $swings[] = ['price' => $high, 'timestamp' => $candles[$i]['timestamp']];

            nextHigh:
        }

        return $swings;
    }

    /**
     * @return array  [['price' => float, 'timestamp' => mixed], ...]
     */
    public function detectSwingLows(array $candles): array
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

            $swings[] = ['price' => $low, 'timestamp' => $candles[$i]['timestamp']];

            nextLow:
        }

        return $swings;
    }

    // -------------------------------------------------------------------------
    // Trend classification — HH / HL / LH / LL
    // -------------------------------------------------------------------------

    private function classifyTrend(array $swingHighs, array $swingLows): array
    {
        $base = ['trend' => 'neutral', 'hh' => false, 'hl' => false, 'lh' => false, 'll' => false];

        if (count($swingHighs) < 2 || count($swingLows) < 2) {
            return $base;
        }

        $lastHigh = end($swingHighs)['price'];
        $prevHigh = $swingHighs[count($swingHighs) - 2]['price'];
        $lastLow  = end($swingLows)['price'];
        $prevLow  = $swingLows[count($swingLows) - 2]['price'];

        $hh = $lastHigh > $prevHigh;
        $hl = $lastLow  > $prevLow;
        $lh = $lastHigh < $prevHigh;
        $ll = $lastLow  < $prevLow;

        $trend = match (true) {
            $hh && $hl => 'bullish',
            $lh && $ll => 'bearish',
            default    => 'neutral',
        };

        return compact('trend', 'hh', 'hl', 'lh', 'll');
    }

    // -------------------------------------------------------------------------
    // BOS — Break of Structure (trend continuation)
    // -------------------------------------------------------------------------

    /**
     * BOS up:   bullish trend  + current close breaks above last swing high.
     * BOS down: bearish trend  + current close breaks below last swing low.
     */
    private function detectBos(array $candle, string $trend, array $swingHighs, array $swingLows): ?array
    {
        if ($trend === 'bullish' && ! empty($swingHighs)) {
            $level = end($swingHighs);
            if ($candle['close'] > $level['price']) {
                return ['direction' => 'up', 'level' => $level['price'], 'timestamp' => $level['timestamp']];
            }
        }

        if ($trend === 'bearish' && ! empty($swingLows)) {
            $level = end($swingLows);
            if ($candle['close'] < $level['price']) {
                return ['direction' => 'down', 'level' => $level['price'], 'timestamp' => $level['timestamp']];
            }
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // CHOCH — Change of Character (potential trend reversal)
    // -------------------------------------------------------------------------

    /**
     * CHOCH up:   bearish trend  + current close breaks above the last swing high (LH broken).
     * CHOCH down: bullish trend  + current close breaks below the last swing low  (HL broken).
     */
    private function detectChoch(array $candle, string $trend, array $swingHighs, array $swingLows): ?array
    {
        if ($trend === 'bearish' && ! empty($swingHighs)) {
            $level = end($swingHighs);
            if ($candle['close'] > $level['price']) {
                return ['direction' => 'up', 'level' => $level['price'], 'timestamp' => $level['timestamp']];
            }
        }

        if ($trend === 'bullish' && ! empty($swingLows)) {
            $level = end($swingLows);
            if ($candle['close'] < $level['price']) {
                return ['direction' => 'down', 'level' => $level['price'], 'timestamp' => $level['timestamp']];
            }
        }

        return null;
    }
}
