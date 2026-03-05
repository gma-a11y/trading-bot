<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class MarketScannerService
{
    public function __construct(
        private readonly CandleCacheService     $cache,
        private readonly MarketStructureService $structure,
        private readonly LiquidityService       $liquidity,
        private readonly OrderBlockService      $orderblocks,
        private readonly FairValueGapService    $fvg,
        private readonly VolumeService          $volume,
        private readonly StrategyService        $strategy,
    ) {}

    /**
     * Run the full analysis pipeline for one market × interval.
     *
     * Called on every candle close. Reads candles from the in-memory cache,
     * runs each service in order, writes results back into the MarketState,
     * evaluates signals, and persists any new signals to the database.
     *
     * @return array  Signals that were generated (may be empty)
     */
    public function scan(string $market, string $interval): array
    {
        $candles = $this->cache->getCandles($market, $interval);

        if (empty($candles)) {
            return [];
        }

        // --- Phase 1: market structure ---
        $structure = $this->structure->analyze($candles);
        $this->cache->updateState($market, $interval, 'structure', $structure);

        if ($structure) {
            Log::info(sprintf('[STRUCTURE] %s %s trend=%s bos=%s choch=%s',
                $market,
                $interval,
                $structure['trend'],
                $structure['bos']   ? $structure['bos']['direction']   : 'none',
                $structure['choch'] ? $structure['choch']['direction'] : 'none',
            ));
        }

        // --- Phase 2: liquidity ---
        $liquidity = $this->liquidity->analyze($candles);
        $this->cache->updateState($market, $interval, 'liquidity', $liquidity);

        // --- Phase 3: orderblocks ---
        $orderblocks = $this->orderblocks->analyze($candles);
        $this->cache->updateState($market, $interval, 'orderblocks', $orderblocks);

        // --- Phase 4: fair value gaps ---
        $fvgs = $this->fvg->analyze($candles);
        $this->cache->updateState($market, $interval, 'fairValueGaps', $fvgs);

        // --- Phase 5: volume ---
        $volume = $this->volume->analyze($candles);
        $this->cache->updateState($market, $interval, 'volume', $volume);

        // --- Phase 6: strategy ---
        $state   = $this->cache->getState($market, $interval);
        $signals = $this->strategy->evaluateState($market, $interval, $state);

        if (! empty($signals)) {
            $saved = $this->strategy->saveSignals($signals);

            if ($saved > 0) {
                Log::info(sprintf('[SIGNAL] %d new signal(s) saved — %s %s', $saved, $market, $interval));
            }

            $this->cache->updateState($market, $interval, 'lastSignal', end($signals));
        }

        return $signals;
    }
}
