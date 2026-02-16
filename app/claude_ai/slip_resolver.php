<?php

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlip;
use App\Models\HistoricalSlip;
use App\Models\LegPerformance;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class SlipResolver
{
    // Outcome constants matching controller
    const OUTCOME_WON = 'won';
    const OUTCOME_LOST = 'lost';
    const OUTCOME_VOID = 'void';
    const OUTCOME_PENDING = 'pending';
    const OUTCOME_ERROR = 'error';

    public function __construct(
        private LegEvaluator $legEvaluator,
        private PerformanceCalculator $performanceCalculator
    ) {}

    /**
     * Resolve all generated slips and return DTO with results
     */
    public function resolveAll(Collection $generatedSlips, array $matchResults, Carbon $resolvedAt): ResolutionResult
    {
        try {
            Log::info('[SLIP RESOLVER] Starting slip resolution', [
                'total_slips' => $generatedSlips->count()
            ]);

            if ($generatedSlips->isEmpty()) {
                Log::warning('[SLIP RESOLVER] No slips to resolve');
                return ResolutionResult::empty();
            }

            $historicalSlipsData = [];
            $legPerformancesData = [];
            $resultDistribution = [
                'won' => 0,
                'lost' => 0,
                'void' => 0,
                'error' => 0
            ];

            foreach ($generatedSlips as $generatedSlip) {
                try {
                    $slipResolution = $this->resolveSingleSlip($generatedSlip, $matchResults, $resolvedAt);
                    
                    $historicalSlipsData[] = $slipResolution['historical_slip'];
                    $legPerformancesData = array_merge($legPerformancesData, $slipResolution['leg_performances']);
                    $resultDistribution[$slipResolution['result']]++;
                    
                } catch (\Exception $e) {
                    Log::error('[SLIP RESOLUTION FAILED] Failed to resolve slip', [
                        'slip_id' => $generatedSlip->slip_id ?? 'unknown',
                        'generated_slip_id' => $generatedSlip->id ?? 'unknown',
                        'error' => $e->getMessage()
                    ]);
                    
                    // Create error slip
                    $errorSlip = $this->createErrorSlip($generatedSlip, $e->getMessage(), $resolvedAt);
                    $historicalSlipsData[] = $errorSlip;
                    $resultDistribution['error']++;
                }
            }

            $resolutionResult = new ResolutionResult(
                historicalSlips: $historicalSlipsData,
                legPerformances: $legPerformancesData,
                resultDistribution: $resultDistribution,
                totalSlips: $generatedSlips->count(),
                totalLegs: count($legPerformancesData)
            );

            Log::info('[SLIP RESOLVER] Completed slip resolution', [
                'slips_resolved' => $generatedSlips->count(),
                'result_distribution' => $resultDistribution,
                'legs_evaluated' => count($legPerformancesData)
            ]);

            return $resolutionResult;

        } catch (\Exception $e) {
            Log::error('[SLIP RESOLVER FAILED] Resolution process failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            throw new \RuntimeException(
                "Slip resolution process failed: " . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Resolve a single generated slip with all its legs
     */
    private function resolveSingleSlip(GeneratedSlip $generatedSlip, array $matchResults, Carbon $resolvedAt): array
    {
        $legs = $generatedSlip->legs;

        if (!$legs || $legs->isEmpty()) {
            throw new \RuntimeException("Generated slip has no legs");
        }

        Log::info('[SLIP EVALUATION START]', [
            'slip_id' => $generatedSlip->slip_id,
            'total_legs' => $legs->count(),
            'total_odds' => $generatedSlip->total_odds,
            'stake' => $generatedSlip->stake
        ]);

        $slipResult = self::OUTCOME_WON; // Assume winning until proven otherwise
        $hasVoidLeg = false;
        $legPerformancesData = [];

        // Evaluate each leg
        foreach ($legs as $legIndex => $leg) {
            $legEvaluation = $this->legEvaluator->evaluate($leg, $matchResults);

            // Prepare leg performance data
            $legPerformanceData = $this->prepareLegPerformanceData(
                null, // historical_slip_id will be set after creating HistoricalSlip
                $leg,
                $legEvaluation,
                $legIndex,
                $matchResults,
                $resolvedAt
            );
            
            $legPerformancesData[] = $legPerformanceData;

            Log::info('[LEG EVALUATION]', [
                'slip_id' => $generatedSlip->slip_id,
                'leg_index' => $legIndex,
                'match_id' => $leg->match_id,
                'market' => $leg->market,
                'selection' => $leg->selection,
                'outcome' => $legEvaluation['outcome'],
                'actual_score' => $legEvaluation['actual_score'] ?? 'N/A'
            ]);

            // If any leg lost, entire slip is lost
            if ($legEvaluation['outcome'] === self::OUTCOME_LOST) {
                $slipResult = self::OUTCOME_LOST;
                Log::info('[SLIP LOST] Leg failed', [
                    'slip_id' => $generatedSlip->slip_id,
                    'failed_leg' => $legIndex,
                    'market' => $leg->market,
                    'selection' => $leg->selection
                ]);
                break; // No need to evaluate further
            }

            // Track void/pending legs
            if (in_array($legEvaluation['outcome'], [self::OUTCOME_VOID, self::OUTCOME_PENDING])) {
                $hasVoidLeg = true;
            }
        }

        // If no legs lost but at least one void, slip is void
        if ($slipResult === self::OUTCOME_WON && $hasVoidLeg) {
            $slipResult = self::OUTCOME_VOID;
        }

        // Calculate payout
        $payout = ($slipResult === self::OUTCOME_WON)
            ? $generatedSlip->stake * $generatedSlip->total_odds
            : (($slipResult === self::OUTCOME_VOID) ? $generatedSlip->stake : 0.0);

        // Calculate performance score
        $performanceScore = $this->performanceCalculator->calculateSlipPerformance(
            (float) ($generatedSlip->confidence_score ?? 0.5),
            $generatedSlip->risk_level ?? 'medium',
            $slipResult,
            $payout,
            (float) $generatedSlip->stake
        );

        // Prepare historical slip data
        $historicalSlipData = [
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id' => $generatedSlip->slip_id,
            'total_odds' => (float) $generatedSlip->total_odds,
            'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level' => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake' => (float) $generatedSlip->stake,
            'result' => $slipResult,
            'payout' => $payout,
            'performance_score' => $performanceScore,
            'settled_at' => $resolvedAt,
            'generated_slip_id' => $generatedSlip->id,
        ];

        // Update generated slip status
        $generatedSlip->update([
            'status' => 'resolved',
            'result' => $slipResult,
            'resolution_state' => 'resolved',
            'resolved_at' => $resolvedAt,
            'updated_at' => now()
        ]);

        Log::info('[SLIP RESOLVED]', [
            'slip_id' => $generatedSlip->slip_id,
            'result' => $slipResult,
            'total_legs' => count($legPerformancesData),
            'payout' => $payout,
            'performance_score' => $performanceScore
        ]);

        return [
            'historical_slip' => $historicalSlipData,
            'leg_performances' => $legPerformancesData,
            'result' => $slipResult
        ];
    }

    /**
     * Prepare leg performance data array
     */
    private function prepareLegPerformanceData(
        ?int $historicalSlipId,
        $leg,
        array $legEvaluation,
        int $legIndex,
        array $matchResults,
        Carbon $resolvedAt
    ): array {
        $matchId = (string) $leg->match_id;
        $matchResult = $matchResults[$matchId] ?? null;

        $homeGoals = isset($matchResult['home_goals']) ? (int) $matchResult['home_goals'] : null;
        $awayGoals = isset($matchResult['away_goals']) ? (int) $matchResult['away_goals'] : null;
        $halftimeHomeGoals = isset($matchResult['halftime_home_goals']) ? (int) $matchResult['halftime_home_goals'] : null;
        $halftimeAwayGoals = isset($matchResult['halftime_away_goals']) ? (int) $matchResult['halftime_away_goals'] : null;

        $odds = (float) $leg->odds;
        $impliedProbability = $odds > 0 ? (1 / $odds) : 0;
        $wasCorrectPick = ($legEvaluation['outcome'] === self::OUTCOME_WON);

        $payoutMultiplier = match($legEvaluation['outcome']) {
            self::OUTCOME_WON => $odds,
            self::OUTCOME_VOID => 1.0,
            default => 0.0
        };

        $performanceScore = $this->performanceCalculator->calculateLegPerformance(
            $wasCorrectPick,
            $odds,
            $impliedProbability,
            $leg->confidence ?? 0.5
        );

        $valueScore = $this->performanceCalculator->calculateValueScore(
            $wasCorrectPick,
            $impliedProbability,
            $leg->confidence ?? 0.5
        );

        $preMatchConfidence = $leg->confidence ?? 0.5;
        $wasOvervalued = ($impliedProbability > $preMatchConfidence) && !$wasCorrectPick;
        $wasUndervalued = ($impliedProbability < $preMatchConfidence) && $wasCorrectPick;

        return [
            'historical_slip_id' => $historicalSlipId,
            'match_id' => $leg->match_id,
            'leg_identifier' => $leg->id,
            'leg_position' => $legIndex + 1,
            'market' => $leg->market,
            'selection' => $leg->selection,
            'odds' => $odds,
            'implied_probability' => $impliedProbability,
            'result' => $legEvaluation['outcome'],
            'payout_multiplier' => $payoutMultiplier,
            'home_goals' => $homeGoals,
            'away_goals' => $awayGoals,
            'halftime_home_goals' => $halftimeHomeGoals,
            'halftime_away_goals' => $halftimeAwayGoals,
            'match_metadata' => [
                'home_team' => $leg->home_team ?? null,
                'away_team' => $leg->away_team ?? null,
                'match_date' => $leg->match_date ?? null,
                'league' => $leg->league ?? null
            ],
            'performance_score' => $performanceScore,
            'value_score' => $valueScore,
            'was_correct_pick' => $wasCorrectPick,
            'handicap_value' => $this->extractHandicapValue($leg->market, $leg->selection),
            'over_under_line' => $this->extractOverUnderLine($leg->market, $leg->selection),
            'score_prediction' => $this->extractScorePrediction($leg->market, $leg->selection),
            'evaluation_data' => [
                'predicted_outcome' => $leg->selection,
                'actual_outcome' => $legEvaluation['actual_score'] ?? null,
                'evaluation_notes' => $legEvaluation['notes'] ?? null,
                'confidence' => $preMatchConfidence,
                'implied_probability' => $impliedProbability,
                'value_assessment' => [
                    'was_overvalued' => $wasOvervalued,
                    'was_undervalued' => $wasUndervalued,
                    'value_score' => $valueScore
                ]
            ],
            'comparison_data' => [
                'home_goals' => $homeGoals,
                'away_goals' => $awayGoals,
                'halftime_home_goals' => $halftimeHomeGoals,
                'halftime_away_goals' => $halftimeAwayGoals,
                'total_goals' => $homeGoals !== null && $awayGoals !== null ? $homeGoals + $awayGoals : null
            ],
            'performance_notes' => $legEvaluation['notes'] ?? null,
            'pre_match_confidence' => $preMatchConfidence,
            'actual_probability' => $wasCorrectPick ? 1.0 : 0.0,
            'was_overvalued' => $wasOvervalued,
            'was_undervalued' => $wasUndervalued,
            'correlated_leg_id' => null,
            'correlation_strength' => null,
            'settled_at' => $resolvedAt,
            'evaluated_at' => now(),
        ];
    }

    /**
     * Create error slip data when resolution fails
     */
    private function createErrorSlip(GeneratedSlip $generatedSlip, string $errorMessage, Carbon $resolvedAt): array
    {
        return [
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id' => $generatedSlip->slip_id,
            'total_odds' => (float) $generatedSlip->total_odds,
            'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level' => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake' => (float) $generatedSlip->stake,
            'result' => self::OUTCOME_VOID,
            'payout' => 0.0,
            'performance_score' => 0.0,
            'error_message' => $errorMessage,
            'settled_at' => $resolvedAt,
            'generated_slip_id' => $generatedSlip->id,
        ];
    }

    private function extractHandicapValue(string $market, string $selection): ?float
    {
        if (!str_contains(strtoupper($market), 'HANDICAP')) {
            return null;
        }

        if (preg_match('/([+-]?\d+\.?\d*)/', $selection, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    private function extractOverUnderLine(string $market, string $selection): ?float
    {
        if (!str_contains(strtoupper($market), 'OVER') && !str_contains(strtoupper($market), 'UNDER')) {
            return null;
        }

        if (preg_match('/(\d+\.?\d*)/', $selection, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    private function extractScorePrediction(string $market, string $selection): ?string
    {
        if (!str_contains(strtoupper($market), 'CORRECT') && !str_contains(strtoupper($market), 'SCORE')) {
            return null;
        }

        return $selection;
    }
}
