<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MasterSlip;
use App\Models\HistoricalSlip;
use App\Http\Requests\ResolveSlipRequest;
use App\Services\SlipResolution\SlipResolutionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class SlipResolutionController extends Controller
{
    public function __construct(
        private SlipResolutionService $resolutionService
    ) {}

    /**
     * Resolve slips for a master slip with match results
     * 
     * @param ResolveSlipRequest $request Validated request with master_slip_id and match_results
     * @return JsonResponse
     */
    public function resolveSlips(ResolveSlipRequest $request): JsonResponse
    {
        $masterSlipId = $request->master_slip_id;

        try {
            // Find the master slip
            $masterSlip = MasterSlip::findOrFail($masterSlipId);

            Log::info('[CONTROLLER] Starting slip resolution', [
                'master_slip_id' => $masterSlip->id,
                'master_slip_name' => $masterSlip->name,
                'total_matches' => count($request->match_results),
                'request_ip' => $request->ip()
            ]);

            // Execute resolution through service layer
            $resolutionSummary = $this->resolutionService->resolve(
                $masterSlip,
                $request->match_results,
                now()
            );

            // Refresh master slip to get updated counts
            $masterSlip->refresh();

            Log::info('[CONTROLLER] Slip resolution completed successfully', [
                'master_slip_id' => $masterSlip->id,
                'total_won' => $resolutionSummary['result_distribution']['won'] ?? 0,
                'total_lost' => $resolutionSummary['result_distribution']['lost'] ?? 0,
                'total_void' => $resolutionSummary['result_distribution']['void'] ?? 0
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Slip resolved successfully',
                'data' => [
                    'master_slip' => [
                        'id' => $masterSlip->id,
                        'name' => $masterSlip->name,
                        'status' => $masterSlip->resolution_state,
                        'resolved_at' => $masterSlip->resolved_at?->toIso8601String(),
                        'total_won' => $resolutionSummary['result_distribution']['won'] ?? 0,
                        'total_lost' => $resolutionSummary['result_distribution']['lost'] ?? 0,
                        'total_void' => $resolutionSummary['result_distribution']['void'] ?? 0,
                        'total_errors' => $resolutionSummary['result_distribution']['error'] ?? 0,
                    ],
                    'resolution_summary' => $resolutionSummary
                ]
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::warning('[CONTROLLER] Master slip not found', [
                'master_slip_id' => $masterSlipId
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
                'error' => 'MASTER_SLIP_NOT_FOUND'
            ], 404);

        } catch (\RuntimeException $e) {
            Log::error('[CONTROLLER] Resolution service failed', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage(),
                'previous_error' => $e->getPrevious()?->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Slip resolution failed',
                'error' => 'RESOLUTION_FAILED',
                'details' => config('app.debug') ? $e->getMessage() : 'An error occurred during slip resolution'
            ], 500);

        } catch (\Exception $e) {
            Log::error('[CONTROLLER] Unexpected error during resolution', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred',
                'error' => 'INTERNAL_SERVER_ERROR',
                'details' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Get historical slips for a master slip with filtering and pagination
     * 
     * @param int $masterSlipId
     * @param Request $request
     * @return JsonResponse
     */
    public function getHistoricalSlips(int $masterSlipId, Request $request): JsonResponse
    {
        try {
            $masterSlip = MasterSlip::findOrFail($masterSlipId);

            $query = HistoricalSlip::where('master_slip_id', $masterSlipId);

            // Apply filters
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

            $perPage = min((int) $request->get('per_page', 20), 100); // Max 100 per page
            
            // Eager load relational legs with matches
            $historicalSlips = $query->with('legs.match')->paginate($perPage);

            // Transform with relational leg data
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
                    'error_message' => $slip->error_message,
                    'legs' => $slip->legs->map(function ($leg) {
                        return [
                            'id' => $leg->id,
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
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
                'error' => 'MASTER_SLIP_NOT_FOUND'
            ], 404);

        } catch (\Exception $e) {
            Log::error('[GET HISTORICAL SLIPS ERROR]', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve historical slips',
                'error' => 'QUERY_FAILED',
                'details' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Get a single historical slip with full details
     * 
     * @param int $id Historical slip ID
     * @return JsonResponse
     */
    public function getHistoricalSlip(int $id): JsonResponse
    {
        try {
            $historicalSlip = HistoricalSlip::with('legs.match')->findOrFail($id);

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
                    'error_message' => $historicalSlip->error_message,
                    'settled_at' => $historicalSlip->settled_at?->toIso8601String(),
                    'created_at' => $historicalSlip->created_at?->toIso8601String(),
                    'updated_at' => $historicalSlip->updated_at?->toIso8601String(),
                    'legs' => $historicalSlip->legs->map(function ($leg) {
                        return [
                            'id' => $leg->id,
                            'match_id' => (int) $leg->match_id,
                            'leg_position' => $leg->leg_position,
                            'home_team' => optional($leg->match)->home_team,
                            'away_team' => optional($leg->match)->away_team,
                            'market' => $leg->market,
                            'selection' => $leg->selection,
                            'odds' => (float) $leg->odds,
                            'implied_probability' => (float) $leg->implied_probability,
                            'result' => $leg->result,
                            'payout_multiplier' => (float) $leg->payout_multiplier,
                            'home_goals' => $leg->home_goals,
                            'away_goals' => $leg->away_goals,
                            'halftime_home_goals' => $leg->halftime_home_goals,
                            'halftime_away_goals' => $leg->halftime_away_goals,
                            'performance_score' => (float) $leg->performance_score,
                            'value_score' => (float) $leg->value_score,
                            'was_correct_pick' => (bool) $leg->was_correct_pick,
                            'was_overvalued' => (bool) $leg->was_overvalued,
                            'was_undervalued' => (bool) $leg->was_undervalued,
                            'handicap_value' => $leg->handicap_value,
                            'over_under_line' => $leg->over_under_line,
                            'score_prediction' => $leg->score_prediction,
                            'performance_notes' => $leg->performance_notes,
                            'evaluation_data' => $leg->evaluation_data,
                            'comparison_data' => $leg->comparison_data,
                            'settled_at' => $leg->settled_at?->toIso8601String(),
                        ];
                    })->values(),
                ]
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Historical slip not found',
                'error' => 'HISTORICAL_SLIP_NOT_FOUND'
            ], 404);

        } catch (\Exception $e) {
            Log::error('[GET HISTORICAL SLIP ERROR]', [
                'historical_slip_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve historical slip',
                'error' => 'QUERY_FAILED',
                'details' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Get resolution statistics for a master slip
     * 
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function getResolutionStats(int $masterSlipId): JsonResponse
    {
        try {
            $masterSlip = MasterSlip::findOrFail($masterSlipId);
            $historicalSlips = HistoricalSlip::where('master_slip_id', $masterSlipId)->get();

            if ($historicalSlips->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No resolution data found for this slip',
                    'error' => 'NO_DATA'
                ], 404);
            }

            $totalSlips = $historicalSlips->count();
            $wonSlips = $historicalSlips->where('result', 'won')->count();
            $lostSlips = $historicalSlips->where('result', 'lost')->count();
            $voidSlips = $historicalSlips->where('result', 'void')->count();
            $errorSlips = $historicalSlips->where('result', 'error')->count();

            $totalStaked = $historicalSlips->sum('stake');
            $totalPayout = $historicalSlips->sum('payout');
            $totalProfit = $totalPayout - $totalStaked;

            // Risk level performance
            $riskPerformance = [];
            foreach (['low', 'medium', 'high'] as $risk) {
                $slips = $historicalSlips->where('risk_level', $risk);
                if ($slips->isNotEmpty()) {
                    $riskPerformance[$risk] = [
                        'total_slips' => $slips->count(),
                        'won_slips' => $slips->where('result', 'won')->count(),
                        'win_rate' => round(($slips->where('result', 'won')->count() / $slips->count()) * 100, 2),
                        'average_performance_score' => round($slips->avg('performance_score') ?? 0, 2),
                        'total_staked' => round($slips->sum('stake'), 2),
                        'total_payout' => round($slips->sum('payout'), 2),
                        'profit' => round($slips->sum('payout') - $slips->sum('stake'), 2),
                    ];
                }
            }

            $stats = [
                'master_slip' => [
                    'id' => $masterSlip->id,
                    'name' => $masterSlip->name,
                    'resolution_state' => $masterSlip->resolution_state,
                    'resolved_at' => $masterSlip->resolved_at?->toIso8601String()
                ],
                'summary' => [
                    'total_slips' => $totalSlips,
                    'won_slips' => $wonSlips,
                    'lost_slips' => $lostSlips,
                    'void_slips' => $voidSlips,
                    'error_slips' => $errorSlips,
                    'win_rate' => $totalSlips > 0 ? round(($wonSlips / $totalSlips) * 100, 2) : 0,
                    'total_staked' => round($totalStaked, 2),
                    'total_payout' => round($totalPayout, 2),
                    'total_profit' => round($totalProfit, 2),
                    'roi' => $totalStaked > 0 ? round(($totalProfit / $totalStaked) * 100, 2) : 0,
                ],
                'average_performance_score' => round($historicalSlips->avg('performance_score') ?? 0, 2),
                'risk_level_performance' => $riskPerformance,
            ];

            return response()->json([
                'success' => true,
                'data' => $stats
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
                'error' => 'MASTER_SLIP_NOT_FOUND'
            ], 404);

        } catch (\Exception $e) {
            Log::error('[GET RESOLUTION STATS ERROR]', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to get resolution statistics',
                'error' => 'STATS_CALCULATION_FAILED',
                'details' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Delete historical slips for a master slip
     * WARNING: This is destructive and affects ML training data
     * 
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function deleteHistoricalSlips(int $masterSlipId): JsonResponse
    {
        try {
            DB::beginTransaction();

            $masterSlip = MasterSlip::findOrFail($masterSlipId);
            $historicalSlips = HistoricalSlip::where('master_slip_id', $masterSlipId)->get();

            if ($historicalSlips->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'No historical slips found for this master slip',
                    'error' => 'NO_DATA'
                ], 404);
            }

            $count = $historicalSlips->count();

            // Delete dependent leg performances first
            foreach ($historicalSlips as $slip) {
                $slip->legs()->delete();
            }

            // Delete historical slips
            HistoricalSlip::where('master_slip_id', $masterSlipId)->delete();

            // Reset master slip resolution state
            $masterSlip->update([
                'resolution_state' => 'pending',
                'resolved_at' => null,
                'total_won_slips' => 0,
                'total_lost_slips' => 0,
                'total_void_slips' => 0,
                'total_error_slips' => 0,
            ]);

            DB::commit();

            Log::warning('[HISTORICAL SLIPS DELETED] Resolution data purged', [
                'master_slip_id' => $masterSlipId,
                'deleted_count' => $count
            ]);

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted {$count} historical slip(s)",
                'data' => [
                    'deleted_count' => $count,
                    'master_slip_id' => $masterSlipId
                ]
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
                'error' => 'MASTER_SLIP_NOT_FOUND'
            ], 404);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[DELETE HISTORICAL SLIPS ERROR]', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete historical slips',
                'error' => 'DELETE_FAILED',
                'details' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
}
