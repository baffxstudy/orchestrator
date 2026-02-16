<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MasterSlip;
use App\Models\GeneratedSlip;
use App\Models\HistoricalSlip;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Models\LegPerformance; // ✅ NEW MODEL IMPORT
use App\Models\MatchModel;
use App\Models\GeneratedSlipLeg;
use App\Services\SlipResolutionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class SlipResolutionController extends Controller
{
    protected $resolutionService;

    // Constants for consistent outcome handling
    const OUTCOME_WON = 'won';
    const OUTCOME_LOST = 'lost';
    const OUTCOME_VOID = 'void';
    const OUTCOME_PENDING = 'pending';
    const OUTCOME_ERROR = 'error';

    public function __construct(SlipResolutionService $resolutionService)
    {
        $this->resolutionService = $resolutionService;
    }

    /**
     * MARKET TYPE NORMALIZATION LAYER
     * Single source of truth for market code mapping
     */
    private function normalizeMarketType(string $market): string
    {
        $market = strtolower(trim($market));
        $market = str_replace(['_market', ' market'], '', $market);

        $normalizationMap = [
            // Match Result variations
            '1x2' => 'MATCH_RESULT',
            'match_result' => 'MATCH_RESULT',
            'full_time_result' => 'MATCH_RESULT',
            'fulltime result' => 'MATCH_RESULT',
            'full time result' => 'MATCH_RESULT',
            'winner' => 'MATCH_RESULT',
            'match winner' => 'MATCH_RESULT',

            // Over/Under variations
            'over/under' => 'OVER_UNDER',
            'over_under' => 'OVER_UNDER',
            'total_goals' => 'OVER_UNDER',
            'total goals' => 'OVER_UNDER',
            'goals over/under' => 'OVER_UNDER',
            'ou' => 'OVER_UNDER',

            // Both Teams To Score
            'btts' => 'BTTS',
            'both_teams_score' => 'BTTS',
            'both teams score' => 'BTTS',
            'both teams to score' => 'BTTS',
            'gg' => 'BTTS',

            // Correct Score
            'correct_score' => 'CORRECT_SCORE',
            'correct score' => 'CORRECT_SCORE',
            'score' => 'CORRECT_SCORE',
            'exact score' => 'CORRECT_SCORE',

            // Asian Handicap
            'asian_handicap' => 'ASIAN_HANDICAP',
            'asian handicap' => 'ASIAN_HANDICAP',
            'handicap' => 'ASIAN_HANDICAP',
            'ahc' => 'ASIAN_HANDICAP',

            // Draw No Bet
            'draw_no_bet' => 'DRAW_NO_BET',
            'draw no bet' => 'DRAW_NO_BET',
            'dnb' => 'DRAW_NO_BET',

            // Halftime
            'halftime' => 'HALF_TIME',
            'half_time' => 'HALF_TIME',
            'half time' => 'HALF_TIME',
            'ht' => 'HALF_TIME',
            'halftime_result' => 'HALF_TIME',
            'half time result' => 'HALF_TIME',

            // Halftime/Fulltime
            'halftime/fulltime' => 'HT_FT',
            'ht/ft' => 'HT_FT',
            'half_time_full_time' => 'HT_FT',
            'double_result' => 'HT_FT',
            'ht_ft' => 'HT_FT',

            // Double Chance
            'double_chance' => 'DOUBLE_CHANCE',
            'double chance' => 'DOUBLE_CHANCE',
            'dc' => 'DOUBLE_CHANCE',

            // Odd/Even
            'odd/even' => 'ODD_EVEN',
            'odd_even' => 'ODD_EVEN',
            'odd or even' => 'ODD_EVEN',
        ];

        // Return normalized market type or original if not found
        return $normalizationMap[$market] ?? strtoupper($market);
    }

    /**
     * Main resolution endpoint - coordinates the entire slip resolution process
     */
    public function resolveSlips(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'master_slip_id' => 'required|integer|exists:master_slips,id',
            'match_results' => 'required|array',
            'match_results.*.home_goals' => 'required|integer|min:0',
            'match_results.*.away_goals' => 'required|integer|min:0',
            'match_results.*.halftime_home_goals' => 'nullable|integer|min:0',
            'match_results.*.halftime_away_goals' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {
            $masterSlip = MasterSlip::findOrFail($request->input('master_slip_id'));
            $matchResults = $request->input('match_results');
            $resolvedAt = now();

            Log::info('[RESOLUTION START] Beginning slip resolution', [
                'master_slip_id' => $masterSlip->id,
                'total_matches' => count($matchResults)
            ]);

            // Update match results in database
            $this->updateMatchResults($matchResults);

            // Resolve all generated slips for this master slip
            $resolutionSummary = $this->resolveGeneratedSlips(
                $masterSlip,
                $matchResults,
                $resolvedAt
            );

            // Update master slip with resolution state
            $masterSlip->update([
                'resolution_state' => 'resolved',
                'resolved_at' => $resolvedAt,
                'updated_at' => now(),
                'total_won_slips' => $resolutionSummary['result_distribution']['won'],
                'total_lost_slips' => $resolutionSummary['result_distribution']['lost'],
                'total_void_slips' => $resolutionSummary['result_distribution']['void'],
                'total_error_slips' => $resolutionSummary['result_distribution']['error']
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Slip resolved successfully',
                'data' => [
                    'master_slip' => [
                        'id' => $masterSlip->id,
                        'name' => $masterSlip->name,
                        'status' => $masterSlip->resolution_state,
                        'resolved_at' => $masterSlip->resolved_at,
                        'total_won' => $resolutionSummary['result_distribution']['won'],
                        'total_lost' => $resolutionSummary['result_distribution']['lost'],
                        'total_pending' => $resolutionSummary['result_distribution']['void'],
                    ],
                    'resolution_summary' => $resolutionSummary
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('[RESOLUTION FAILED] Slip resolution failed', [
                'master_slip_id' => $request->input('master_slip_id'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to resolve slip: ' . $e->getMessage(),
                'error_details' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Update match results in the database
     */
    private function updateMatchResults(array $matchResults): void
    {
        foreach ($matchResults as $matchId => $results) {
            $match = MatchModel::find($matchId);

            if (!$match) {
                Log::warning('[MATCH NOT FOUND] Match not found for result update', [
                    'match_id' => $matchId
                ]);
                continue;
            }

            $updateData = [
                'home_goals' => (int) $results['home_goals'],
                'away_goals' => (int) $results['away_goals'],
                'status' => 'finished',
                'is_completed' => true,
                'updated_at' => now()
            ];

            // Add halftime scores if provided
            if (isset($results['halftime_home_goals']) && $results['halftime_home_goals'] !== '') {
                $updateData['halftime_home_goals'] = (int) $results['halftime_home_goals'];
            }

            if (isset($results['halftime_away_goals']) && $results['halftime_away_goals'] !== '') {
                $updateData['halftime_away_goals'] = (int) $results['halftime_away_goals'];
            }

            $match->update($updateData);

            Log::info('[MATCH UPDATED] Match results updated', [
                'match_id' => $matchId,
                'home_goals' => $updateData['home_goals'],
                'away_goals' => $updateData['away_goals'],
                'halftime' => isset($updateData['halftime_home_goals']) ?
                    $updateData['halftime_home_goals'] . '-' . $updateData['halftime_away_goals'] : 'N/A'
            ]);
        }
    }

    /**
     * Resolve all generated slips for a master slip
     */
    private function resolveGeneratedSlips(
        MasterSlip $masterSlip,
        array $matchResults,
        Carbon $resolvedAt
    ): array {
        $generatedSlips = $masterSlip->generatedSlips ?? collect();

        if ($generatedSlips->isEmpty()) {
            Log::warning('[NO SLIPS] No generated slips found for master slip', [
                'master_slip_id' => $masterSlip->id
            ]);

            return [
                'generated_slips' => 0,
                'historical_slips' => 0,
                'result_distribution' => [
                    'won' => 0,
                    'lost' => 0,
                    'void' => 0,
                    'error' => 0
                ]
            ];
        }

        Log::info('[RESOLVING SLIPS] Processing generated slips', [
            'total_slips' => $generatedSlips->count()
        ]);

        $historicalSlips = [];
        $resultDistribution = [
            'won' => 0,
            'lost' => 0,
            'void' => 0,
            'error' => 0
        ];

        foreach ($generatedSlips as $generatedSlip) {
            try {
                if (!$generatedSlip->legs || $generatedSlip->legs->isEmpty()) {
                    Log::warning('[NO LEGS] Generated slip has no legs in database', [
                        'generated_slip_id' => $generatedSlip->id,
                        'slip_id' => $generatedSlip->slip_id
                    ]);

                    $this->createErrorHistoricalSlip(
                        $generatedSlip,
                        'No legs found in database',
                        $resolvedAt
                    );
                    $resultDistribution['error']++;
                    continue;
                }

                $historicalSlip = $this->resolveSingleSlip(
                    $generatedSlip,
                    $matchResults,
                    $resolvedAt
                );

                if ($historicalSlip) {
                    $historicalSlips[] = $historicalSlip;
                    $resultDistribution[$historicalSlip->result]++;
                }

            } catch (\Exception $e) {
                Log::error('[SLIP RESOLUTION ERROR] Failed to resolve generated slip', [
                    'generated_slip_id' => $generatedSlip->id,
                    'slip_id' => $generatedSlip->slip_id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);

                $resultDistribution['error']++;
                $this->createErrorHistoricalSlip($generatedSlip, $e->getMessage(), $resolvedAt);
            }
        }

        return [
            'generated_slips' => $generatedSlips->count(),
            'historical_slips' => count($historicalSlips),
            'result_distribution' => $resultDistribution
        ];
    }

    /**
     * ✅ REFACTORED: Resolve a single generated slip using relational leg_performances
     */
    private function resolveSingleSlip(
        GeneratedSlip $generatedSlip,
        array $matchResults,
        Carbon $resolvedAt
    ): ?HistoricalSlip {
        $legs = $generatedSlip->legs;

        if (!$legs || $legs->isEmpty()) {
            return null;
        }

        $slipResult = self::OUTCOME_WON; // Assume winning until proven otherwise
        $hasVoidLeg = false;

        Log::info('[SLIP EVALUATION START]', [
            'slip_id' => $generatedSlip->slip_id,
            'total_legs' => $legs->count(),
            'total_odds' => $generatedSlip->total_odds,
            'stake' => $generatedSlip->stake
        ]);

        // ✅ Step 1: Create HistoricalSlip first (without legacy_legs JSON)
        $historicalSlip = HistoricalSlip::create([
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id' => $generatedSlip->slip_id,
            'total_odds' => (float) $generatedSlip->total_odds,
            'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level' => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake' => (float) $generatedSlip->stake,
            'result' => self::OUTCOME_PENDING, // Will be updated after evaluation
            'payout' => 0.0, // Will be calculated after evaluation
            'performance_score' => 0.0, // Will be calculated after evaluation
            // ✅ NO 'legs' or 'legacy_legs' JSON field
            'settled_at' => null, // Will be set after resolution
            'created_at' => now(),
            'updated_at' => now()
        ]);

        // ✅ Step 2: Evaluate and create LegPerformance records
        foreach ($legs as $legIndex => $leg) {
            // Evaluate the leg
            $legEvaluation = $this->evaluateSingleLeg($leg, $matchResults);

            // ✅ Create LegPerformance record
            $this->createLegPerformance(
                $historicalSlip,
                $leg,
                $legEvaluation,
                $legIndex,
                $matchResults,
                $resolvedAt
            );

            Log::info('[LEG EVALUATION]', [
                'slip_id' => $generatedSlip->slip_id,
                'leg_index' => $legIndex,
                'match_id' => $leg->match_id,
                'market' => $leg->market,
                'selection' => $leg->selection,
                'outcome' => $legEvaluation['outcome'],
                'actual_score' => $legEvaluation['actual_score'] ?? 'N/A',
                'notes' => $legEvaluation['notes'] ?? 'N/A'
            ]);

            // Lost leg = entire slip is lost (no need to continue)
            if ($legEvaluation['outcome'] === self::OUTCOME_LOST) {
                $slipResult = self::OUTCOME_LOST;
                Log::info('[SLIP LOST] Leg failed', [
                    'slip_id' => $generatedSlip->slip_id,
                    'failed_leg' => $legIndex,
                    'market' => $leg->market,
                    'selection' => $leg->selection,
                    'reason' => $legEvaluation['notes'] ?? 'Prediction incorrect'
                ]);
                break; // Stop immediately - slip cannot win
            }

            // Track void/pending legs (refund scenarios)
            if (in_array($legEvaluation['outcome'], [self::OUTCOME_VOID, self::OUTCOME_PENDING])) {
                $hasVoidLeg = true;
            }
        }

        // If no legs lost but at least one void, slip is void
        if ($slipResult === self::OUTCOME_WON && $hasVoidLeg) {
            $slipResult = self::OUTCOME_VOID;
            Log::info('[SLIP VOID] At least one void leg', [
                'slip_id' => $generatedSlip->slip_id,
                'void_count' => $historicalSlip->legs()->where('result', self::OUTCOME_VOID)->count()
            ]);
        }

        // Calculate payout and performance
        $payout = ($slipResult === self::OUTCOME_WON)
            ? $generatedSlip->stake * $generatedSlip->total_odds
            : 0.0;

        $performanceScore = $this->calculatePerformanceScore(
            (float) ($generatedSlip->confidence_score ?? 0.5),
            $generatedSlip->risk_level ?? 'medium',
            $slipResult,
            $payout,
            (float) $generatedSlip->stake
        );

        // ✅ Step 3: Update HistoricalSlip with final result
        $historicalSlip->update([
            'result' => $slipResult,
            'payout' => $payout,
            'performance_score' => $performanceScore,
            'settled_at' => $resolvedAt,
            'updated_at' => now()
        ]);

        // Update GeneratedSlip status
        $generatedSlip->update([
            'status' => 'resolved',
            'result' => $slipResult,
            'resolution_state' => 'resolved',
            'resolved_at' => $resolvedAt,
            'updated_at' => now()
        ]);

        Log::info('[SLIP RESOLVED] Generated slip resolved', [
            'slip_id' => $generatedSlip->slip_id,
            'result' => $slipResult,
            'total_legs' => $historicalSlip->legs()->count(),
            'won_legs' => $historicalSlip->legs()->where('result', self::OUTCOME_WON)->count(),
            'lost_legs' => $historicalSlip->legs()->where('result', self::OUTCOME_LOST)->count(),
            'void_legs' => $historicalSlip->legs()->where('result', self::OUTCOME_VOID)->count(),
            'payout' => $payout,
            'performance_score' => $performanceScore
        ]);

        return $historicalSlip;
    }

    /**
     * ✅ NEW METHOD: Create LegPerformance record with comprehensive data
     */
    private function createLegPerformance(
        HistoricalSlip $historicalSlip,
        GeneratedSlipLeg $leg,
        array $legEvaluation,
        int $legIndex,
        array $matchResults,
        Carbon $resolvedAt
    ): LegPerformance {
        $matchId = (string) $leg->match_id;
        $matchResult = $matchResults[$matchId] ?? null;

        // Extract match score data
        $homeGoals = isset($matchResult['home_goals']) ? (int) $matchResult['home_goals'] : null;
        $awayGoals = isset($matchResult['away_goals']) ? (int) $matchResult['away_goals'] : null;
        $halftimeHomeGoals = isset($matchResult['halftime_home_goals']) ? (int) $matchResult['halftime_home_goals'] : null;
        $halftimeAwayGoals = isset($matchResult['halftime_away_goals']) ? (int) $matchResult['halftime_away_goals'] : null;

        // Calculate implied probability from odds
        $odds = (float) $leg->odds;
        $impliedProbability = $odds > 0 ? (1 / $odds) : 0;

        // Determine payout multiplier based on outcome
        $payoutMultiplier = match($legEvaluation['outcome']) {
            self::OUTCOME_WON => $odds,
            self::OUTCOME_VOID => 1.0,
            default => 0.0
        };

        // Determine if pick was correct
        $wasCorrectPick = ($legEvaluation['outcome'] === self::OUTCOME_WON);

        // Extract market-specific values
        $handicapValue = $this->extractHandicapValue($leg->market, $leg->selection);
        $overUnderLine = $this->extractOverUnderLine($leg->market, $leg->selection);
        $scorePrediction = $this->extractScorePrediction($leg->market, $leg->selection);

        // Calculate performance score (0-100 scale)
        $performanceScore = $this->calculateLegPerformanceScore(
            $wasCorrectPick,
            $odds,
            $impliedProbability,
            $leg->confidence ?? 0.5
        );

        // Calculate value score (actual vs implied probability)
        $valueScore = $this->calculateValueScore(
            $wasCorrectPick,
            $impliedProbability,
            $leg->confidence ?? 0.5
        );

        // Determine over/undervalued
        $preMatchConfidence = $leg->confidence ?? 0.5;
        $wasOvervalued = ($impliedProbability > $preMatchConfidence) && !$wasCorrectPick;
        $wasUndervalued = ($impliedProbability < $preMatchConfidence) && $wasCorrectPick;

        // Build evaluation data JSON
        $evaluationData = [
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
        ];

        // Build comparison data JSON
        $comparisonData = [
            'home_goals' => $homeGoals,
            'away_goals' => $awayGoals,
            'halftime_home_goals' => $halftimeHomeGoals,
            'halftime_away_goals' => $halftimeAwayGoals,
            'total_goals' => $homeGoals !== null && $awayGoals !== null ? $homeGoals + $awayGoals : null
        ];

        // Build match metadata JSON
        $matchMetadata = [
            'home_team' => $leg->home_team ?? null,
            'away_team' => $leg->away_team ?? null,
            'match_date' => $leg->match_date ?? null,
            'league' => $leg->league ?? null
        ];

        // ✅ Create LegPerformance record
        return LegPerformance::create([
            'historical_slip_id' => $historicalSlip->id,
            'match_id' => $leg->match_id,
            'leg_identifier' => $leg->id, // Reference to GeneratedSlipLeg
            'leg_position' => $legIndex + 1,
            'market' => $leg->market,
            'selection' => $leg->selection,
            'odds' => $odds,
            'implied_probability' => $impliedProbability,
            'result' => $legEvaluation['outcome'],
            'payout_multiplier' => $payoutMultiplier,

            // Match scores
            'home_goals' => $homeGoals,
            'away_goals' => $awayGoals,
            'halftime_home_goals' => $halftimeHomeGoals,
            'halftime_away_goals' => $halftimeAwayGoals,

            // JSON metadata
            'match_metadata' => $matchMetadata,

            // Performance metrics
            'performance_score' => $performanceScore,
            'value_score' => $valueScore,
            'was_correct_pick' => $wasCorrectPick,

            // Market-specific values
            'handicap_value' => $handicapValue,
            'over_under_line' => $overUnderLine,
            'score_prediction' => $scorePrediction,

            // Evaluation data
            'evaluation_data' => $evaluationData,
            'comparison_data' => $comparisonData,

            // Notes
            'performance_notes' => $legEvaluation['notes'] ?? null,

            // Confidence and probability tracking
            'pre_match_confidence' => $preMatchConfidence,
            'actual_probability' => $wasCorrectPick ? 1.0 : 0.0, // Realized outcome
            'was_overvalued' => $wasOvervalued,
            'was_undervalued' => $wasUndervalued,

            // Correlation (can be set later by analytics)
            'correlated_leg_id' => null,
            'correlation_strength' => null,

            // Timestamps
            'settled_at' => $resolvedAt,
            'evaluated_at' => now(),
            'created_at' => now(),
            'updated_at' => now()
        ]);
    }

    /**
     * ✅ NEW: Extract handicap value from selection string
     */
    private function extractHandicapValue(string $market, string $selection): ?float
    {
        $normalizedMarket = $this->normalizeMarketType($market);

        if ($normalizedMarket !== 'ASIAN_HANDICAP') {
            return null;
        }

        // Extract number from selection like "Home -1.5" or "Away +0.5"
        if (preg_match('/([+-]?\d+\.?\d*)/', $selection, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    /**
     * ✅ NEW: Extract over/under line from selection string
     */
    private function extractOverUnderLine(string $market, string $selection): ?float
    {
        $normalizedMarket = $this->normalizeMarketType($market);

        if ($normalizedMarket !== 'OVER_UNDER') {
            return null;
        }

        // Extract number from selection like "Over 2.5" or "Under 1.5"
        if (preg_match('/(\d+\.?\d*)/', $selection, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    /**
     * ✅ NEW: Extract score prediction from selection string
     */
    private function extractScorePrediction(string $market, string $selection): ?string
    {
        $normalizedMarket = $this->normalizeMarketType($market);

        if ($normalizedMarket !== 'CORRECT_SCORE') {
            return null;
        }

        // Return the selection itself for correct score markets
        return $selection;
    }

    /**
     * ✅ NEW: Calculate leg-level performance score (0-100 scale)
     */
    private function calculateLegPerformanceScore(
        bool $wasCorrectPick,
        float $odds,
        float $impliedProbability,
        float $confidence
    ): float {
        if (!$wasCorrectPick) {
            return 0.0;
        }

        // Base score for winning
        $baseScore = 50.0;

        // Bonus for higher odds (riskier picks that paid off)
        $oddsBonus = min(25.0, ($odds - 1.0) * 5.0);

        // Bonus for confidence alignment (high confidence + win)
        $confidenceBonus = $confidence * 25.0;

        $totalScore = $baseScore + $oddsBonus + $confidenceBonus;

        return min(100.0, $totalScore);
    }

    /**
     * ✅ NEW: Calculate value score (how good was the bet in hindsight)
     */
    private function calculateValueScore(
        bool $wasCorrectPick,
        float $impliedProbability,
        float $confidence
    ): float {
        // If lost, value score is negative
        if (!$wasCorrectPick) {
            return -abs($confidence - $impliedProbability) * 100;
        }

        // If won, positive value score based on edge
        $edge = $confidence - $impliedProbability;
        return max(0.0, $edge * 100);
    }

    /**
     * Evaluate a single leg with enhanced validation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateSingleLeg($leg, array $matchResults): array
    {
        // Validate leg has required fields
        if (!isset($leg->market) || !isset($leg->selection)) {
            Log::warning('[LEG VALIDATION] Leg missing required fields', [
                'match_id' => $leg->match_id ?? 'unknown',
                'leg_data' => $leg
            ]);
            return [
                'match_id' => $leg->match_id ?? 'unknown',
                'market' => 'unknown',
                'selection' => 'unknown',
                'odds' => (float) ($leg->odds ?? 0),
                'outcome' => self::OUTCOME_VOID,
                'notes' => 'Invalid leg data structure'
            ];
        }

        // Validate selection isn't empty
        $selection = trim($leg->selection ?? '');
        if (empty($selection)) {
            return [
                'match_id' => $leg->match_id,
                'market' => $leg->market,
                'selection' => '',
                'odds' => (float) $leg->odds,
                'outcome' => self::OUTCOME_VOID,
                'notes' => 'Empty selection value'
            ];
        }

        $matchId = (string) $leg->match_id;

        if (!isset($matchResults[$matchId])) {
            return [
                'match_id' => $leg->match_id,
                'market' => $leg->market,
                'selection' => $leg->selection,
                'odds' => (float) $leg->odds,
                'outcome' => self::OUTCOME_PENDING,
                'notes' => 'No match result provided'
            ];
        }

        $matchResult = $matchResults[$matchId];

        // Validate goal data exists
        if (!isset($matchResult['home_goals']) || !isset($matchResult['away_goals'])) {
            Log::warning('[MISSING GOALS] Match result missing goal data', [
                'match_id' => $matchId,
                'result_keys' => array_keys($matchResult)
            ]);
            return [
                'match_id' => $leg->match_id,
                'market' => $leg->market,
                'selection' => $leg->selection,
                'odds' => (float) $leg->odds,
                'outcome' => self::OUTCOME_VOID,
                'notes' => 'Missing goal data'
            ];
        }

        $homeGoals = (int) $matchResult['home_goals'];
        $awayGoals = (int) $matchResult['away_goals'];
        $halftimeHomeGoals = isset($matchResult['halftime_home_goals']) ? (int) $matchResult['halftime_home_goals'] : null;
        $halftimeAwayGoals = isset($matchResult['halftime_away_goals']) ? (int) $matchResult['halftime_away_goals'] : null;

        $normalizedMarket = $this->normalizeMarketType($leg->market);

        // Dispatch to market-specific evaluation
        try {
            $selection = trim($leg->selection ?? '');

            $outcome = match ($normalizedMarket) {
                'MATCH_RESULT' => $this->evaluateMatchResult($selection, $homeGoals, $awayGoals),
                'BTTS' => $this->evaluateBtts($selection, $homeGoals, $awayGoals),
                'OVER_UNDER' => $this->evaluateOverUnder($selection, $homeGoals, $awayGoals),
                'CORRECT_SCORE' => $this->evaluateCorrectScore($selection, $homeGoals, $awayGoals),
                'HALF_TIME' => $this->evaluateHalftime($selection, $halftimeHomeGoals, $halftimeAwayGoals),
                'HT_FT' => $this->evaluateHtFt($selection, $homeGoals, $awayGoals, $halftimeHomeGoals, $halftimeAwayGoals),
                'ASIAN_HANDICAP' => $this->evaluateAsianHandicap($selection, $homeGoals, $awayGoals),
                'DRAW_NO_BET' => $this->evaluateDrawNoBet($selection, $homeGoals, $awayGoals),
                'DOUBLE_CHANCE' => $this->evaluateDoubleChance($selection, $homeGoals, $awayGoals),
                'ODD_EVEN' => $this->evaluateOddEven($selection, $homeGoals, $awayGoals),
                default => self::OUTCOME_VOID
            };
        } catch (\Exception $e) {
            Log::warning('[EVALUATION ERROR] Market evaluation failed', [
                'market' => $normalizedMarket,
                'selection' => $selection,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return self::OUTCOME_VOID;
        }

        return [
            'match_id' => $leg->match_id,
            'market' => $normalizedMarket,
            'selection' => $leg->selection,
            'odds' => (float) $leg->odds,
            'outcome' => $outcome,
            'actual_score' => "{$homeGoals}-{$awayGoals}",
            'notes' => $this->generateOutcomeNotes($normalizedMarket, $leg->selection, $outcome, $homeGoals, $awayGoals)
        ];
    }

    /**
     * ✅ NEW: Generate human-readable notes for outcome
     */
    private function generateOutcomeNotes(
        string $market,
        string $selection,
        string $outcome,
        int $homeGoals,
        int $awayGoals
    ): string {
        $actualScore = "{$homeGoals}-{$awayGoals}";

        return match($outcome) {
            self::OUTCOME_WON => "✓ {$market}: {$selection} was correct ({$actualScore})",
            self::OUTCOME_LOST => "✗ {$market}: {$selection} was incorrect ({$actualScore})",
            self::OUTCOME_VOID => "⊘ {$market}: {$selection} was voided ({$actualScore})",
            self::OUTCOME_PENDING => "⏳ {$market}: {$selection} is pending",
            default => "? Unknown outcome"
        };
    }

    /**
     * Helper method to normalize team selection
     * ✅ UNCHANGED - Normalization logic preserved
     */
    private function normalizeTeamSelection(string $selection): ?string
    {
        $selection = strtolower(trim($selection));
        
        $map = [
            'home' => '1', '1' => '1', 'h' => '1', 'home win' => '1',
            'draw' => 'x', 'x' => 'x', 'd' => 'x',
            'away' => '2', '2' => '2', 'a' => '2', 'away win' => '2'
        ];
        
        // Check for direct match
        if (isset($map[$selection])) {
            return $map[$selection];
        }
        
        // Try to split by common separators and find first match
        $parts = preg_split('/[\s\-\_\/]+/', $selection);
        foreach ($parts as $part) {
            if (isset($map[$part])) {
                return $map[$part];
            }
        }
        
        return null;
    }

    /**
     * MATCH RESULT evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateMatchResult(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = $this->normalizeTeamSelection($selection);
        
        if ($normalized === null) {
            Log::warning('[MATCH RESULT PARSE ERROR] Invalid selection', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        if ($homeGoals > $awayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($awayGoals > $homeGoals) {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === 'x') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    /**
     * BTTS evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateBtts(string $selection, int $homeGoals, int $awayGoals): string
    {
        $selection = strtolower(trim($selection));
        $bothScored = ($homeGoals > 0 && $awayGoals > 0);

        if ($selection === 'yes' || $selection === 'gg' || $selection === 'btts yes') {
            return $bothScored ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($selection === 'no' || $selection === 'ng' || $selection === 'btts no') {
            return !$bothScored ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }

        return self::OUTCOME_VOID;
    }

    /**
     * Over/Under evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateOverUnder(string $selection, int $homeGoals, int $awayGoals): string
    {
        $totalGoals = $homeGoals + $awayGoals;

        // Support patterns: "Over 2.5", "2.5 Over", "over2.5", "UNDER 3", "U2.5"
        if (!preg_match('/(over|under|o|u)\s*([\d\.]+)|([\d\.]+)\s*(over|under|o|u)/i', $selection, $matches)) {
            Log::warning('[PARSE ERROR] Over/Under selection parse failed', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        $direction = strtolower($matches[1] ?? $matches[4] ?? '');
        $line = (float) ($matches[2] ?? $matches[3] ?? 0);

        // Normalize direction
        if ($direction === 'o' || $direction === 'over') {
            $direction = 'over';
        } elseif ($direction === 'u' || $direction === 'under') {
            $direction = 'under';
        }

        // Check if line is whole number (within floating point tolerance)
        $isWholeNumber = (abs($line - round($line)) < 0.001);

        if ($direction === 'over') {
            if ($totalGoals > $line) {
                return self::OUTCOME_WON;
            } elseif ($isWholeNumber && $totalGoals == $line) {
                return self::OUTCOME_VOID; // Push on exact match for whole numbers
            } else {
                return self::OUTCOME_LOST;
            }
        } elseif ($direction === 'under') {
            if ($totalGoals < $line) {
                return self::OUTCOME_WON;
            } elseif ($isWholeNumber && $totalGoals == $line) {
                return self::OUTCOME_VOID; // Push on exact match for whole numbers
            } else {
                return self::OUTCOME_LOST;
            }
        }

        return self::OUTCOME_VOID;
    }

    /**
     * Correct Score evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateCorrectScore(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = strtolower(str_replace([' ', ':'], '-', trim($selection)));
        $actualScore = "{$homeGoals}-{$awayGoals}";

        return ($normalized === $actualScore) ? self::OUTCOME_WON : self::OUTCOME_LOST;
    }

    /**
     * Halftime evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateHalftime(?string $selection, ?int $halftimeHomeGoals, ?int $halftimeAwayGoals): string
    {
        // Must have halftime data
        if ($halftimeHomeGoals === null || $halftimeAwayGoals === null) {
            Log::info('[HALFTIME VOID] Halftime data missing - resolving to void', [
                'selection' => $selection,
                'ht_home_goals' => $halftimeHomeGoals,
                'ht_away_goals' => $halftimeAwayGoals
            ]);
            return self::OUTCOME_VOID;
        }

        // Validate halftime goals are non-negative
        if ($halftimeHomeGoals < 0 || $halftimeAwayGoals < 0) {
            Log::warning('[HALFTIME INVALID] Halftime data corrupted - resolving to void', [
                'selection' => $selection,
                'ht_home_goals' => $halftimeHomeGoals,
                'ht_away_goals' => $halftimeAwayGoals
            ]);
            return self::OUTCOME_VOID;
        }

        $normalized = $this->normalizeTeamSelection($selection ?? '');
        
        if ($normalized === null) {
            Log::warning('[HALFTIME PARSE ERROR] Unrecognized halftime selection', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        if ($halftimeHomeGoals > $halftimeAwayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($halftimeAwayGoals > $halftimeHomeGoals) {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === 'x') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    /**
     * HT/FT evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateHtFt(
        string $selection,
        int $homeGoals,
        int $awayGoals,
        ?int $halftimeHomeGoals,
        ?int $halftimeAwayGoals
    ): string {
        // Basic checks
        if ($halftimeHomeGoals === null || $halftimeAwayGoals === null) {
            Log::info('[HT/FT VOID] Halftime data missing - resolving to void', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        // Split on common separators
        $parts = preg_split('/[\/|\\\\]+/', strtolower(trim($selection)));
        if ($parts === false || count($parts) !== 2) {
            // Try other separators like '-' or whitespace
            $parts = preg_split('/[\-:\s]+/', strtolower(trim($selection)), 2);
            if ($parts === false || count($parts) !== 2) {
                Log::warning('[HT/FT PARSE ERROR] Invalid HT/FT selection format', [
                    'selection' => $selection
                ]);
                return self::OUTCOME_VOID;
            }
        }

        list($htSelectionRaw, $ftSelectionRaw) = $parts;
        $htSelectionRaw = trim($htSelectionRaw);
        $ftSelectionRaw = trim($ftSelectionRaw);

        // Evaluate HT
        $htOutcome = $this->evaluateHalftime($htSelectionRaw, $halftimeHomeGoals, $halftimeAwayGoals);
        if ($htOutcome === self::OUTCOME_VOID) {
            Log::info('[HT/FT HT VOID] Halftime bet is void - entire HT/FT voids', [
                'selection' => $selection,
                'ht_outcome' => $htOutcome
            ]);
            return self::OUTCOME_VOID;
        }

        // Evaluate FT
        $ftOutcome = $this->evaluateMatchResult($ftSelectionRaw, $homeGoals, $awayGoals);

        // Both must win for HT/FT to win
        if ($htOutcome === self::OUTCOME_WON && $ftOutcome === self::OUTCOME_WON) {
            return self::OUTCOME_WON;
        } else {
            return self::OUTCOME_LOST;
        }
    }

    /**
     * Asian Handicap evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateAsianHandicap(string $selection, int $homeGoals, int $awayGoals): string
    {
        $originalSelection = trim($selection);
        $s = strtolower(trim($selection));

        // Try to capture team and handicap in either order
        $team = null;
        $handicap = null;

        // Pattern 1: "home -1.5" or "away +0.5"
        if (preg_match('/\b(home|away)\b.*?([+-]?\d+(\.\d+)?)/i', $s, $m)) {
            $team = strtolower(trim($m[1]));
            $handicap = (float) str_replace(' ', '', $m[2]);
        }
        // Pattern 2: "-1.5 home" or "+0.5 away"
        elseif (preg_match('/([+-]?\d+(\.\d+)?)\s*(home|away)?/i', $s, $m2)) {
            $handicap = (float) str_replace(' ', '', $m2[1]);
            if (!empty($m2[3])) {
                $team = strtolower(trim($m2[3]));
            }
        }

        // If no team provided, default to 'home'
        if ($team === null) {
            $team = 'home';
        }

        if ($handicap === null) {
            Log::warning('[ASIAN HANDICAP PARSE FAILED] Could not parse handicap', [
                'selection' => $originalSelection
            ]);
            return self::OUTCOME_VOID;
        }

        // Use absolute fractional logic
        $absFraction = abs($handicap) - floor(abs($handicap));
        $fractionRounded = round($absFraction, 3);

        // Helper to evaluate a single (whole or half) handicap
        $evalSingle = function (string $team, float $handicap, int $homeGoals, int $awayGoals) use ($fractionRounded) {
            // Apply handicap to the selected team
            if ($team === 'home') {
                $adjustedHome = $homeGoals + $handicap;
                $adjustedAway = $awayGoals;
            } else {
                $adjustedHome = $homeGoals;
                $adjustedAway = $awayGoals + $handicap;
            }

            $diff = $adjustedHome - $adjustedAway;

            // If handicap is a half (e.g. x.25, x.75), we shouldn't have ties
            if ($fractionRounded > 0.01 && $fractionRounded < 0.99) {
                if ($diff > 0) {
                    return self::OUTCOME_WON;
                } elseif ($diff < 0) {
                    return self::OUTCOME_LOST;
                } else {
                    return self::OUTCOME_VOID;
                }
            }

            // Whole handicap
            if ($diff > 0) {
                return self::OUTCOME_WON;
            } elseif ($diff < 0) {
                return self::OUTCOME_LOST;
            } else {
                return self::OUTCOME_VOID; // Push
            }
        };

        // For quarter handicaps, split the stake across two whole/half handicaps
        if (abs($fractionRounded - 0.25) < 0.01 || abs($fractionRounded - 0.75) < 0.01) {
            $lower = floor($handicap * 2) / 2;
            $upper = ceil($handicap * 2) / 2;

            $outcomeLower = $evalSingle($team, $lower, $homeGoals, $awayGoals);
            $outcomeUpper = $evalSingle($team, $upper, $homeGoals, $awayGoals);

            if ($outcomeLower === self::OUTCOME_WON && $outcomeUpper === self::OUTCOME_WON) {
                return self::OUTCOME_WON;
            } elseif ($outcomeLower === self::OUTCOME_LOST && $outcomeUpper === self::OUTCOME_LOST) {
                return self::OUTCOME_LOST;
            } else {
                return self::OUTCOME_VOID; // Half win/loss becomes void for simplicity
            }
        }

        // For whole or half handicaps
        return $evalSingle($team, $handicap, $homeGoals, $awayGoals);
    }

    /**
     * Draw No Bet evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateDrawNoBet(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = $this->normalizeTeamSelection($selection);
        
        if ($normalized === null || $normalized === 'x') {
            Log::warning('[DRAW NO BET PARSE ERROR] Invalid selection for Draw No Bet', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        if ($homeGoals === $awayGoals) {
            return self::OUTCOME_VOID; // Draw = refund
        }

        if ($homeGoals > $awayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    /**
     * Double Chance evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateDoubleChance(string $selection, int $homeGoals, int $awayGoals): string
    {
        $selection = strtolower(trim($selection));
        $selection = str_replace([' ', '-', '_'], '', $selection);

        $actualResult = '';
        if ($homeGoals > $awayGoals) {
            $actualResult = '1';
        } elseif ($awayGoals > $homeGoals) {
            $actualResult = '2';
        } else {
            $actualResult = 'x';
        }

        $doubleChanceMap = [
            '1x' => ['1', 'x'],
            'x1' => ['1', 'x'],
            '12' => ['1', '2'],
            '21' => ['1', '2'],
            'x2' => ['x', '2'],
            '2x' => ['x', '2'],
            'homedraw' => ['1', 'x'],
            'homeoraway' => ['1', '2'],
            'awaydraw' => ['x', '2'],
        ];

        if (!isset($doubleChanceMap[$selection])) {
            Log::warning('[DOUBLE CHANCE PARSE ERROR] Invalid double chance selection', [
                'selection' => $selection
            ]);
            return self::OUTCOME_VOID;
        }

        $winningResults = $doubleChanceMap[$selection];

        return in_array($actualResult, $winningResults) ? self::OUTCOME_WON : self::OUTCOME_LOST;
    }

    /**
     * Odd/Even evaluation
     * ✅ UNCHANGED - Market evaluation logic preserved
     */
    private function evaluateOddEven(string $selection, int $homeGoals, int $awayGoals): string
    {
        $totalGoals = $homeGoals + $awayGoals;
        $isEven = ($totalGoals % 2 === 0);

        $selection = strtolower(trim($selection));

        if ($selection === 'odd') {
            return !$isEven ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($selection === 'even') {
            return $isEven ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }

        return self::OUTCOME_VOID;
    }

    /**
     * Calculate performance score for a slip
     * ✅ UNCHANGED - Slip performance calculation preserved
     */
    private function calculatePerformanceScore(
        float $confidence,
        string $riskLevel,
        string $result,
        float $payout,
        float $stake
    ): float {
        if ($result === self::OUTCOME_ERROR) {
            return 0.0;
        }

        if ($result === self::OUTCOME_VOID) {
            return 50.0; // Neutral score for voided slips
        }

        if ($result === self::OUTCOME_LOST) {
            return max(0.0, 25.0 * (1 - $confidence)); // Partial credit for low confidence losses
        }

        // Win scenario
        $baseScore = 70.0;
        $confidenceBonus = $confidence * 20.0;
        $riskBonus = match($riskLevel) {
            'high' => 10.0,
            'medium' => 5.0,
            'low' => 0.0,
            default => 0.0
        };

        return min(100.0, $baseScore + $confidenceBonus + $riskBonus);
    }

    /**
     * ✅ REFACTORED: Create error historical slip without legacy_legs JSON
     */
    private function createErrorHistoricalSlip(
        GeneratedSlip $generatedSlip,
        string $errorMessage,
        Carbon $resolvedAt
    ): void {
        try {
            HistoricalSlip::create([
                'master_slip_id' => $generatedSlip->master_slip_id,
                'slip_id' => $generatedSlip->slip_id,
                'total_odds' => (float) $generatedSlip->total_odds,
                'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
                'risk_level' => $generatedSlip->risk_level ?? 'medium',
                'variation_type' => $generatedSlip->variation_type ?? 'core',
                'stake' => (float) $generatedSlip->stake,
                'result' => self::OUTCOME_VOID,  // ✅ FIX: Map error to void
                'payout' => 0.0,
                // ✅ NO 'legs' or 'legacy_legs' JSON field
                'error_message' => $errorMessage,
                'settled_at' => $resolvedAt,
                'created_at' => now(),
                'updated_at' => now()
            ]);
        } catch (\Exception $e) {
            Log::error('[ERROR SLIP CREATION FAILED]', [
                'slip_id' => $generatedSlip->slip_id,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * ✅ REFACTORED: Get historical slips with eager-loaded relational legs
     */
    public function getHistoricalSlips($masterSlipId, Request $request)
    {
        try {
            $masterSlip = MasterSlip::find($masterSlipId);

            if (!$masterSlip) {
                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found'
                ], 404);
            }

            $query = HistoricalSlip::where('master_slip_id', $masterSlipId);

            // Filters
            if ($request->has('result') && $request->result !== 'all') {
                $query->where('result', $request->result);
            }

            if ($request->has('risk_level') && $request->risk_level !== 'all') {
                $query->where('risk_level', $request->risk_level);
            }

            if ($request->has('min_performance')) {
                $query->where('performance_score', '>=', (float) $request->min_performance);
            }

            if ($request->has('max_performance')) {
                $query->where('performance_score', '<=', (float) $request->max_performance);
            }

            // Sorting
            $sortBy = $request->get('sort_by', 'performance_score');
            $sortOrder = $request->get('sort_order', 'desc');

            $allowedSortColumns = ['performance_score', 'total_odds', 'stake', 'payout', 'created_at', 'result'];
            if (in_array($sortBy, $allowedSortColumns)) {
                $query->orderBy($sortBy, $sortOrder);
            } else {
                $query->orderBy('performance_score', 'desc');
            }

            $perPage = $request->get('per_page', 20);
            
            // ✅ CRITICAL: Eager load relational legs with matches
            $historicalSlips = $query->with('legs.match')->paginate($perPage);

            // ✅ Transform with relational leg data
            $transformedSlips = $historicalSlips->getCollection()->map(function ($slip) {
                return [
                    'id' => $slip->id,
                    'slip_id' => $slip->slip_id,
                    'result' => $slip->result,
                    'performance_score' => (float) $slip->performance_score,
                    'total_odds' => (float) $slip->total_odds,
                    'confidence_score' => (float) $slip->confidence_score,
                    'risk_level' => $slip->risk_level,
                    'variation_type' => $slip->variation_type,
                    'stake' => (float) $slip->stake,
                    'payout' => (float) $slip->payout,
                    'settled_at' => $slip->settled_at?->toIso8601String(),
                    'created_at' => $slip->created_at?->toIso8601String(),
                    // ✅ Map relational legs instead of legacy_legs JSON
                    'legs' => $slip->legs->map(function ($leg) {
                        return [
                            'match_id' => (int) $leg->match_id,
                            'home_team' => optional($leg->match)->home_team,
                            'away_team' => optional($leg->match)->away_team,
                            'market' => $leg->market,
                            'selection' => $leg->selection,
                            'odds' => (float) $leg->odds,
                            'result' => $leg->result,
                            'home_goals' => $leg->home_goals,
                            'away_goals' => $leg->away_goals,
                            'halftime_home_goals' => $leg->halftime_home_goals,
                            'halftime_away_goals' => $leg->halftime_away_goals,
                            'performance_score' => (float) $leg->performance_score,
                            'value_score' => (float) $leg->value_score,
                            'was_correct_pick' => (bool) $leg->was_correct_pick,
                            'performance_notes' => $leg->performance_notes,
                        ];
                    })->values(),
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $transformedSlips,
                'pagination' => [
                    'total' => $historicalSlips->total(),
                    'per_page' => $historicalSlips->perPage(),
                    'current_page' => $historicalSlips->currentPage(),
                    'last_page' => $historicalSlips->lastPage(),
                    'from' => $historicalSlips->firstItem(),
                    'to' => $historicalSlips->lastItem(),
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('[GET HISTORICAL SLIPS ERROR]', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve historical slips: ' . $e->getMessage()
            ], 500);
        }
    }

        public function getHistoricalSlip($id)
    {
        // ... (rest of method unchanged - maintaining exact response structure)
        try {
            $historicalSlip = HistoricalSlip::find($id);

            if (!$historicalSlip) {
                return response()->json([
                    'success' => false,
                    'message' => 'Historical slip not found'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $historicalSlip->id,
                    'master_slip_id' => $historicalSlip->master_slip_id,
                    'slip_id' => $historicalSlip->slip_id,
                    'result' => $historicalSlip->result,
                    'performance_score' => (float) $historicalSlip->performance_score,
                    'total_odds' => (float) $historicalSlip->total_odds,
                    'confidence_score' => (float) $historicalSlip->confidence_score,
                    'risk_level' => $historicalSlip->risk_level,
                    'variation_type' => $historicalSlip->variation_type,
                    'stake' => (float) $historicalSlip->stake,
                    'payout' => (float) $historicalSlip->payout,
                    'legs' => $historicalSlip->legs ?? [],
                    'market_analysis' => $historicalSlip->market_analysis ?? [],
                    'error_message' => $historicalSlip->error_message,
                    'settled_at' => $historicalSlip->settled_at,
                    'created_at' => $historicalSlip->created_at,
                    'updated_at' => $historicalSlip->updated_at
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to get historical slip', [
                'historical_slip_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve historical slip'
            ], 500);
        }
    }

    /**
     * Calculate risk performance statistics - UNCHANGED
     */
    private function calculateRiskPerformance($historicalSlips): array
    {
        // ... (method unchanged)
        $riskLevels = ['low', 'medium', 'high'];
        $performance = [];

        foreach ($riskLevels as $risk) {
            $slips = $historicalSlips->where('risk_level', $risk);

            if ($slips->isEmpty()) {
                $performance[$risk] = null;
                continue;
            }

            $performance[$risk] = [
                'total_slips' => $slips->count(),
                'won_slips' => $slips->where('result', 'won')->count(),
                'win_rate' => round(($slips->where('result', 'won')->count() / $slips->count()) * 100, 2),
                'average_performance_score' => round($slips->avg('performance_score') ?? 0, 2),
                'total_staked' => round($slips->sum('stake'), 2),
                'total_payout' => round($slips->sum('payout'), 2),
                'profit' => round($slips->sum('payout') - $slips->sum('stake'), 2),
            ];
        }

        return $performance;
    }

    /**
     * Calculate resolution statistics - UNCHANGED
     */
    private function calculateResolutionStats($historicalSlips): array
    {
        // ... (method unchanged)
        $totalSlips = $historicalSlips->count();
        $wonSlips = $historicalSlips->where('result', 'won')->count();
        $lostSlips = $historicalSlips->where('result', 'lost')->count();
        $voidSlips = $historicalSlips->where('result', 'void')->count();

        $totalStaked = $historicalSlips->sum('stake');
        $totalPayout = $historicalSlips->sum('payout');
        $totalProfit = $totalPayout - $totalStaked;

        $marketPerformance = [];
        foreach ($historicalSlips as $slip) {
            $analysis = $slip->market_analysis ?? [];
            foreach ($analysis as $market) {
                $key = $market['market'] . '|' . $market['selection'];
                if (!isset($marketPerformance[$key])) {
                    $marketPerformance[$key] = [
                        'market' => $market['market'],
                        'selection' => $market['selection'],
                        'total' => 0,
                        'won' => 0
                    ];
                }
                $marketPerformance[$key]['total'] += $market['total_occurrences'];
                $marketPerformance[$key]['won'] += $market['won_occurrences'];
            }
        }

        foreach ($marketPerformance as &$market) {
            $market['success_rate'] = $market['total'] > 0
                ? round(($market['won'] / $market['total']) * 100, 2)
                : 0;
        }

        usort($marketPerformance, function ($a, $b) {
            return $b['success_rate'] <=> $a['success_rate'];
        });

        return [
            'summary' => [
                'total_slips' => $totalSlips,
                'won_slips' => $wonSlips,
                'lost_slips' => $lostSlips,
                'void_slips' => $voidSlips,
                'win_rate' => $totalSlips > 0 ? round(($wonSlips / $totalSlips) * 100, 2) : 0,
                'total_staked' => round($totalStaked, 2),
                'total_payout' => round($totalPayout, 2),
                'total_profit' => round($totalProfit, 2),
                'roi' => $totalStaked > 0 ? round(($totalProfit / $totalStaked) * 100, 2) : 0,
            ],
            'market_performance' => array_slice($marketPerformance, 0, 10),
            'average_performance_score' => round($historicalSlips->avg('performance_score') ?? 0, 2),
            'risk_level_performance' => $this->calculateRiskPerformance($historicalSlips),
        ];
    }

    /**
     * Get resolution statistics for a master slip - UNCHANGED
     */
    public function getResolutionStats($masterSlipId)
    {
        // ... (method unchanged - maintaining exact response structure)
        try {
            $masterSlip = MasterSlip::find($masterSlipId);

            if (!$masterSlip) {
                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found'
                ], 404);
            }

            $historicalSlips = HistoricalSlip::where('master_slip_id', $masterSlipId)->get();

            if ($historicalSlips->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No resolution data found for this slip'
                ], 404);
            }

            $stats = $this->calculateResolutionStats($historicalSlips);

            $stats['master_slip'] = [
                'id' => $masterSlip->id,
                'name' => $masterSlip->name,
                'resolution_state' => $masterSlip->resolution_state,
                'resolved_at' => $masterSlip->resolved_at
            ];

            return response()->json([
                'success' => true,
                'data' => $stats
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to get resolution stats', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to get resolution statistics'
            ], 500);
        }
    }


    /**
     * Delete historical slips by master slip ID - UNCHANGED
     */
    public function deleteHistoricalSlipsByMasterSlipId(int $masterSlipId): int
    {
        // ... (method unchanged)
        return DB::transaction(function () use ($masterSlipId) {

            // Fetch historical slips first (for logging + safety)
            $historicalSlips = HistoricalSlip::where('master_slip_id', $masterSlipId)->get();

            if ($historicalSlips->isEmpty()) {
                Log::info('🧹 No historical slips found for master slip', [
                    'master_slip_id' => $masterSlipId
                ]);
                return 0;
            }

            $count = $historicalSlips->count();

            // If you have dependent tables (recommended)
            foreach ($historicalSlips as $slip) {
                if (method_exists($slip, 'legs')) {
                    $slip->legs()->delete();
                }

                if (method_exists($slip, 'metrics')) {
                    $slip->metrics()->delete();
                }
            }

            // Delete parent records
            HistoricalSlip::where('master_slip_id', $masterSlipId)->delete();

            Log::warning('🧨 Historical slips purged', [
                'master_slip_id' => $masterSlipId,
                'deleted_count' => $count
            ]);

            return $count;
        });
    }
}