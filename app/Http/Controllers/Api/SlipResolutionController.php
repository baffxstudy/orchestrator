<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResolveSlipRequest;
use App\Services\SlipResolution\SlipResolutionService;
use Illuminate\Http\JsonResponse;
use App\Models\HistoricalSlip;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\MasterSlip;
use App\Models\GeneratedSlip;
use Illuminate\Support\Facades\Schema;

class SlipResolutionController extends Controller
{
    protected SlipResolutionService $service;

    public function __construct(SlipResolutionService $service)
    {
        $this->service = $service;
    }

    /**
     * Thin controller: validate and delegate to service.
     */
    public function resolveSlips(ResolveSlipRequest $request): JsonResponse
    {
        $payload = $request->validated();

        try {
            $result = $this->service->resolve(
                (int) $payload['master_slip_id'],
                $payload['match_results']
            );

            return response()->json([
                'success' => true,
                'message' => 'Slip resolved successfully',
                'data' => $result->toArray()
            ], 200);
        } catch (\Exception $e) {
            \Log::error('[SLIP RESOLUTION CONTROLLER ERROR]', [
                'master_slip_id' => $payload['master_slip_id'] ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            $status = method_exists($e, 'getCode') && $e->getCode() >= 400 && $e->getCode() < 600
                ? $e->getCode() : 500;

            return response()->json([
                'success' => false,
                'message' => 'Failed to resolve slip: ' . $e->getMessage(),
                'error_details' => config('app.debug') ? $e->getTraceAsString() : null
            ], $status);
        }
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

