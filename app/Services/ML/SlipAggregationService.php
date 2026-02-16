<?php
namespace App\Services\ML;

use App\Models\HistoricalSlip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class SlipAggregationService
{
    /**
     * Aggregate leg-level data into slip-level features.
     */
    public function aggregateSlips(Collection $historicalSlips): Collection
    {
        Log::info('[SLIP AGGREGATION] Starting aggregation', [
            'slip_count' => $historicalSlips->count(),
        ]);

        return $historicalSlips->map(function (HistoricalSlip $slip) {
            return $this->aggregateSingleSlip($slip);
        });
    }

    /**
     * Aggregate a single slip with all business rules.
     */
    private function aggregateSingleSlip(HistoricalSlip $slip): array
    {
        $legs = $slip->legs ?? collect();

        if ($legs->isEmpty()) {
            throw new \InvalidArgumentException("Slip {$slip->id} has no legs for aggregation");
        }

        // ── leg-level aggregations ────────────────────────────────
        $legCount              = $legs->count();
        $averageLegOdds        = $this->calculateAverageLegOdds($legs);
        $averageLegPerformance = $this->calculateAverageLegPerformance($legs);
        $marketDistribution    = $this->calculateMarketDistribution($legs);
        $slipVariance          = $this->calculateSlipVariance($legs);

        // ── slip-level business calculations ──────────────────────
        $slipOutcome        = $this->normalizeOutcome($slip->result);
        $slipProfit         = $this->calculateSlipProfit($slip);
        $slipRoi            = $this->calculateSlipRoi($slip);
        $riskAdjustedReturn = $this->calculateRiskAdjustedReturn($slipRoi, $slipVariance);
        $confidenceAccuracy = $this->calculateConfidenceAccuracy($slip);

        return [
            'slip'                => $slip,
            'legs'                => $legs,
            'aggregated_features' => [
                'leg_count'                     => $legCount,
                'average_leg_odds'              => $averageLegOdds,
                'average_leg_performance_score' => $averageLegPerformance,
                'market_distribution'           => $marketDistribution,
                'slip_variance'                 => $slipVariance,
                'slip_outcome'                  => $slipOutcome,
                'slip_profit'                   => $slipProfit,
                'slip_roi'                      => $slipRoi,
                'risk_adjusted_return'          => $riskAdjustedReturn,
                'confidence_accuracy'           => $confidenceAccuracy,
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────────
    // Outcome normalisation
    // ──────────────────────────────────────────────────────────────

    /**
     * Normalise the outcome string to the canonical set that Python
     * enforces: won | lost | void.
     *
     * The DB may store any casing ("Won", "LOST", etc.).  This is
     * the single place that is resolved so nothing downstream needs
     * to worry about it.
     */
    private function normalizeOutcome(?string $outcome): string
    {
        $normalised = strtolower(trim($outcome ?? ''));

        // Guard: if the value is not in the closed set, log and
        // default to 'lost'.  This is conservative — an unknown
        // outcome should never be labelled as a win.
        if (! in_array($normalised, ['won', 'lost', 'void'], true)) {
            Log::warning('[SLIP AGGREGATION] Unknown outcome value', [
                'raw_value'  => $outcome,
                'defaulting' => 'lost',
            ]);

            return 'lost';
        }

        return $normalised;
    }

    // ──────────────────────────────────────────────────────────────
    // Leg aggregations  (unchanged)
    // ──────────────────────────────────────────────────────────────

    /**
     * Average of all leg odds that are numerically valid (>= 1.0).
     */
    private function calculateAverageLegOdds(Collection $legs): float
    {
        $validOdds = $legs->pluck('odds')->filter(function ($odds) {
            return is_numeric($odds) && $odds >= 1.0;
        });

        if ($validOdds->isEmpty()) {
            return 1.0;
        }

        return round($validOdds->avg(), 4);
    }

    /**
     * Average performance score, normalised from 0-100 → 0-1.
     */
    private function calculateAverageLegPerformance(Collection $legs): float
    {
        $scores = $legs->pluck('performance_score')->filter(function ($score) {
            return is_numeric($score) && $score >= 0.0 && $score <= 100.0;
        });

        if ($scores->isEmpty()) {
            return 0.0;
        }

        return round($scores->avg() / 100.0, 4);
    }

    /**
     * Market-type proportions, normalised to sum to 1.0.
     */
    private function calculateMarketDistribution(Collection $legs): array
    {
        $marketCounts = [];
        $totalLegs    = $legs->count();

        foreach ($legs as $leg) {
            $marketType = $this->normalizeMarketType($leg->market);

            if (! isset($marketCounts[$marketType])) {
                $marketCounts[$marketType] = 0;
            }
            $marketCounts[$marketType]++;
        }

        // Counts → proportions
        $distribution = [];
        foreach ($marketCounts as $market => $count) {
            $distribution[$market] = round($count / $totalLegs, 4);
        }

        // Re-normalise to exactly 1.0 (rounding residuals)
        $total = array_sum($distribution);
        if ($total > 0) {
            foreach ($distribution as $market => $proportion) {
                $distribution[$market] = round($proportion / $total, 4);
            }
        }

        return $distribution;
    }

    /**
     * Map raw market strings to the canonical set used everywhere
     * else in the engine.
     */
    private function normalizeMarketType(string $market): string
    {
        $market = strtolower(trim($market));

        $normalizationMap = [
            'match_result'        => '1x2',
            'full_time_result'    => '1x2',
            'winner'              => '1x2',
            '1x2'                 => '1x2',

            'over_under'          => 'over_under',
            'total_goals'         => 'over_under',
            'ou'                  => 'over_under',

            'btts'                => 'btts',
            'both_teams_score'    => 'btts',
            'both teams to score' => 'btts',

            'correct_score'       => 'correct_score',
            'exact score'         => 'correct_score',

            'asian_handicap'      => 'asian_handicap',
            'handicap'            => 'asian_handicap',

            'draw_no_bet'         => 'draw_no_bet',
            'dnb'                 => 'draw_no_bet',

            'double_chance'       => 'double_chance',
            'dc'                  => 'double_chance',
        ];

        return $normalizationMap[$market] ?? 'other';
    }

    // ──────────────────────────────────────────────────────────────
    // Slip-level calculations  (unchanged)
    // ──────────────────────────────────────────────────────────────

    /**
     * Population variance of leg odds — used to discount ROI.
     */
    private function calculateSlipVariance(Collection $legs): float
    {
        $odds = $legs->pluck('odds')->filter()->toArray();

        if (count($odds) < 2) {
            return 0.0;
        }

        $mean     = array_sum($odds) / count($odds);
        $variance = 0.0;

        foreach ($odds as $odd) {
            $variance += pow($odd - $mean, 2);
        }

        return round($variance / count($odds), 4);
    }

    /** slip_profit = payout − stake */
    private function calculateSlipProfit(HistoricalSlip $slip): float
    {
        return round((float) $slip->payout - (float) $slip->stake, 2);
    }

    /** slip_roi = profit / stake.  Zero stake → 0. */
    private function calculateSlipRoi(HistoricalSlip $slip): float
    {
        $stake = (float) $slip->stake;

        if ($stake <= 0) {
            return 0.0;
        }

        return round($this->calculateSlipProfit($slip) / $stake, 4);
    }

    /** risk_adjusted_return = roi / (1 + variance) */
    private function calculateRiskAdjustedReturn(float $roi, float $variance): float
    {
        if (abs($variance) < 0.0001) {
            return $roi;
        }

        return round($roi / (1 + $variance), 4);
    }

    /**
     * How well did the confidence score predict the outcome?
     *   won  →  confidence          (high confidence + win = accurate)
     *   lost →  1 − confidence      (high confidence + loss = inaccurate)
     *   void →  0.5                 (uninformative)
     */
    private function calculateConfidenceAccuracy(HistoricalSlip $slip): float
    {
        $confidence = max(0.0, min(1.0, (float) $slip->confidence_score));

        return match ($slip->result) {
            'won'   => $confidence,
            'lost'  => 1.0 - $confidence,
            'void'  => 0.5,
            default => 0.5,
        };
    }
}
