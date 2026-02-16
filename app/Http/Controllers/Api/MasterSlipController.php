<?php

// app/Http/Controllers/Api/MasterSlipController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateAlternativeSlipsJob;
use App\Jobs\SendGeneratedSlipsToPhaseTwo;
use App\Models\GeneratedSlip;
use App\Models\MasterSlip;
use App\Models\MasterSlipSelection;
use App\Models\MatchMarket;
use App\Models\MatchModel;
use App\Models\Team_Form;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Master Slip Controller - Complete Unified Version
 *
 * This controller combines:
 * - Modern refactored methods for adding matches with proper snapshots
 * - Legacy API endpoints still required by existing integrations
 *
 * Refactored methods ensure the pivot table (master_slip_matches) is properly
 * populated with ALL required fields including:
 * - market (the market name/type)
 * - selection (the chosen outcome)
 * - odds (the odds value)
 * - match_data (complete market and outcomes snapshot)
 */
class MasterSlipController extends Controller
{
    /**
     * Store a new master slip with matches and markets (LEGACY).
     *
     * Legacy endpoint - still required by some API clients.
     * Creates a master slip and dispatches job for alternative slip generation.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $request->validate([
            'stake'                         => 'numeric|min:1',
            'matches'                       => 'required|array|min:1',
            'matches.*.match_id'            => 'required|exists:matches,id',
            'matches.*.markets'             => 'required|array|min:1',
            'matches.*.markets.*.type'      => 'required|string',
            'matches.*.markets.*.selection' => 'required|string',
            'matches.*.markets.*.odds'      => 'required|numeric|min:1.01',
        ]);

        DB::beginTransaction();
        try {
            $masterSlip = MasterSlip::create([
                'stake'       => $request->stake ?? 100,
                'raw_payload' => $request->all(),
                'status'      => 'pending',
            ]);

            foreach ($request->matches as $matchItem) {
                MasterSlipSelection::create([
                    'master_slip_id' => $masterSlip->id,
                    'match_id'       => $matchItem['match_id'],
                    'markets'        => $matchItem['markets'],
                ]);
            }

            // Dispatch job
            GenerateAlternativeSlipsJob::dispatch($masterSlip->id);

            DB::commit();

            return response()->json([
                'success'        => true,
                'message'        => 'Master Slip submitted. Generating alternatives...',
                'master_slip_id' => $masterSlip->id,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Master Slip creation failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit Master Slip',
            ], 500);
        }
    }

    /**
     * Create or update a master slip with simplified match data.
     *
     * This method accepts a simplified payload format where matches include:
     * - match_id (as string or int)
     * - market (market name like "1x2", "over_under")
     * - selection (outcome like "Home", "Over 2.5")
     * - odds (decimal)
     *
     * The method will:
     * 1. Normalize and sanitize the payload
     * 2. Create/update the master slip
     * 3. Look up match_market_id from market name
     * 4. Look up outcome_key from selection
     * 5. Use refactored logic to attach with full snapshots
     *
     * Example payload:
     * {
     *   "stake": 20,
     *   "currency": "USD",
     *   "name": "My Slip",
     *   "matches": [
     *     {
     *       "match_id": "167",
     *       "market": "1x2",
     *       "selection": "Home",
     *       "odds": 3.51
     *     }
     *   ]
     * }
     *
     * @param Request $request
     * @param string|null $masterSlipId Optional - if provided, updates existing slip
     * @return \Illuminate\Http\JsonResponse
     */
    public function createOrUpdateMasterSlip(Request $request, $masterSlipId = null)
    {
        // Validate the simplified payload structure
        $validated = $request->validate([
            'stake'                 => 'required|numeric|min:0.01',
            'currency'              => 'nullable|string|max:3',
            'name'                  => 'nullable|string|max:255',
            'matches'               => 'required|array|min:1',
            'matches.*.match_id'    => 'required',
            'matches.*.market'      => 'required|string',
            'matches.*.market_name' => 'nullable|string',
            'matches.*.selection'   => 'required|string',
            'matches.*.odds'        => 'required|numeric|min:1.01',
            'matches.*.home_team'   => 'nullable|string',
            'matches.*.away_team'   => 'nullable|string',
            'matches.*.league'      => 'nullable|string',
            'matches.*.match_date'  => 'nullable|string',
        ]);

        // Normalize and sanitize the payload
        $normalized = $this->normalizePayload($validated);

        Log::info('[MasterSlip] Creating/updating master slip with normalized payload', [
            'master_slip_id' => $masterSlipId,
            'stake'          => $normalized['stake'],
            'matches_count'  => count($normalized['matches']),
        ]);

        DB::beginTransaction();
        try {
            // Step 1: Create or load master slip
            if ($masterSlipId) {
                $masterSlip = MasterSlip::findOrFail($masterSlipId);
                $masterSlip->update([
                    'stake'    => $normalized['stake'],
                    'currency' => $normalized['currency'],
                    'name'     => $normalized['name'] ?? $masterSlip->name,
                    'status'   => MasterSlip::STATUS_DRAFT,
                ]);
                Log::info('[MasterSlip] Updated existing master slip', ['id' => $masterSlip->id]);
            } else {
                $masterSlip = MasterSlip::create([
                    'stake'     => $normalized['stake'],
                    'currency'  => $normalized['currency'],
                    'name'      => $normalized['name'],
                    'status'    => MasterSlip::STATUS_DRAFT,
                    'slip_data' => $request->all(),
                ]);
                Log::info('[MasterSlip] Created new master slip', ['id' => $masterSlip->id]);
            }

            // Step 2: Process each match
            $attachedMatches = [];
            $errors          = [];

            foreach ($normalized['matches'] as $index => $matchData) {
                try {
                    $matchId = $matchData['match_id'];

                    // Prevent duplicate match in same slip
                    if ($masterSlip->matches()->where('match_id', $matchId)->exists()) {
                        Log::warning('[MasterSlip] Skipping duplicate match', [
                            'match_id' => $matchId,
                            'index'    => $index,
                        ]);
                        $errors[] = [
                            'match_index' => $index,
                            'match_id'    => $matchId,
                            'error'       => 'This match is already added to the slip',
                        ];
                        continue;
                    }

                    // Verify match exists
                    $match = MatchModel::findOrFail($matchId);

                    // Prepare normalized market and selection for storage
                    $marketForStorage    = strtoupper(trim($matchData['market_name'] ?? $matchData['market']));
                    $selectionForStorage = trim($matchData['selection']);
                    $oddsForStorage      = (float) $matchData['odds'];

                    // Prepare match_data with full context
                    $matchDataForStorage = [
                        'market'     => $marketForStorage,
                        'selection'  => $selectionForStorage,
                        'odds'       => $oddsForStorage,
                        'stored_at'  => now()->toDateTimeString(),
                        // Optional metadata
                        'home_team'  => $matchData['home_team'] ?? $match->home_team ?? null,
                        'away_team'  => $matchData['away_team'] ?? $match->away_team ?? null,
                        'league'     => $matchData['league'] ?? $match->league ?? null,
                        'match_date' => $matchData['match_date'] ?? ($match->match_date ? $match->match_date->toDateString() : null),
                    ];

                    // Attach to pivot table with guaranteed market + selection + odds
                    $masterSlip->matches()->attach($matchId, [
                        'market'     => $marketForStorage,
                        'selection'  => $selectionForStorage,
                        'odds'       => $oddsForStorage,
                        'match_data' => $matchDataForStorage,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $attachedMatches[] = [
                        'match_id'  => $matchId,
                        'market'    => $marketForStorage,
                        'selection' => $selectionForStorage,
                        'odds'      => $oddsForStorage,
                    ];

                    Log::info('[MasterSlip] Match attached to slip', [
                        'master_slip_id' => $masterSlip->id,
                        'match_id'       => $matchId,
                        'market'         => $marketForStorage,
                        'selection'      => $selectionForStorage,
                        'odds'           => $oddsForStorage,
                    ]);

                } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                    $errors[] = [
                        'match_index' => $index,
                        'match_id'    => $matchData['match_id'],
                        'market'      => $matchData['market'],
                        'selection'   => $matchData['selection'],
                        'error'       => 'Match not found in database',
                    ];

                    Log::error('[MasterSlip] Match not found', [
                        'match_index' => $index,
                        'match_id'    => $matchData['match_id'],
                    ]);

                } catch (\Exception $e) {
                    $errors[] = [
                        'match_index' => $index,
                        'match_id'    => $matchData['match_id'],
                        'market'      => $matchData['market'],
                        'selection'   => $matchData['selection'],
                        'error'       => $e->getMessage(),
                    ];

                    Log::error('[MasterSlip] Failed to attach match', [
                        'match_index' => $index,
                        'match_id'    => $matchData['match_id'],
                        'market'      => $matchData['market'],
                        'selection'   => $matchData['selection'],
                        'error'       => $e->getMessage(),
                        'trace'       => $e->getTraceAsString(),
                    ]);
                }
            }

            // Step 3: Recalculate total odds and payout deterministically
            $allOdds = $masterSlip->matches()
                ->pluck('master_slip_matches.odds')
                ->map(fn($value) => (float) $value)
                ->toArray();

            $totalOdds       = ! empty($allOdds) ? array_product($allOdds) : 1.0;
            $estimatedPayout = round($totalOdds * (float) $masterSlip->stake, 2);

            $masterSlip->update([
                'match_count'      => count($allOdds),
                'total_odds'       => round($totalOdds, 4),
                'potential_payout' => $estimatedPayout,
                'estimated_payout' => $estimatedPayout,
            ]);

            DB::commit();

            Log::info('[MasterSlip] Master slip processing complete', [
                'master_slip_id'   => $masterSlip->id,
                'attached_count'   => count($attachedMatches),
                'error_count'      => count($errors),
                'total_odds'       => $totalOdds,
                'estimated_payout' => $estimatedPayout,
            ]);

            // Reload for fresh data
            $masterSlip->load('matches');

            return response()->json([
                'success' => true,
                'message' => 'Master slip created/updated successfully',
                'data'    => [
                    'master_slip_id'   => $masterSlip->id,
                    'stake'            => (float) $masterSlip->stake,
                    'currency'         => $masterSlip->currency,
                    'total_odds'       => (float) $masterSlip->total_odds,
                    'potential_payout' => (float) $masterSlip->potential_payout,
                    'estimated_payout' => (float) $masterSlip->estimated_payout,
                    'match_count'      => $masterSlip->match_count,
                    'attached_matches' => $attachedMatches,
                    'errors'           => $errors,
                    'master_slip'      => $masterSlip, // Full object for reference
                ],
            ], $masterSlipId ? 200 : 201);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            Log::error('[MasterSlip] Resource not found', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
            ], 404);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[MasterSlip] Failed to create/update master slip', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create/update master slip',
                'error'   => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /**
     * Add a match to a master slip (REFACTORED VERSION).
     *
     * This method:
     * 1. Validates the request
     * 2. Loads all required data
     * 3. Creates a snapshot of the market state
     * 4. Stores it in the pivot table
     * 5. Updates slip totals
     *
     * @param Request $request
     * @param string $masterSlipId
     * @return \Illuminate\Http\JsonResponse
     */
    public function addMatchToMasterSlip(Request $request, string $masterSlipId)
    {
        // Validate input parameters first
        $validatedRequest = $request->validate([
            'match_id'        => 'required|integer|exists:matches,id',
            'match_market_id' => 'required|integer|exists:match_markets,id',
            'outcome_key'     => 'required|string',
        ]);

        Log::info('[MasterSlip] Adding match to slip', [
            'master_slip_id'  => $masterSlipId,
            'match_id'        => $validatedRequest['match_id'],
            'match_market_id' => $validatedRequest['match_market_id'],
            'outcome_key'     => $validatedRequest['outcome_key'],
        ]);

        try {
            // Load the master slip with proper error handling
            $masterSlip = $this->loadMasterSlip($masterSlipId);

            // Check for duplicate match
            $this->validateNoDuplicateMatch($masterSlip, $validatedRequest['match_id']);

            // Load match with full context
            $match = $this->loadMatchWithContext($validatedRequest['match_id']);

            // Find and validate the specific match market
            $matchMarket = $this->findMatchMarket(
                $validatedRequest['match_market_id'],
                $match->id
            );

            // Find and validate the outcome
            $outcome = $this->findMarketOutcome(
                $matchMarket,
                $validatedRequest['outcome_key']
            );

            // ATOMIC OPERATION: Attach match with complete snapshot
            DB::transaction(function () use ($masterSlip, $match, $matchMarket, $outcome) {
                $this->attachMatchToSlip($masterSlip, $match, $matchMarket, $outcome);
                $this->updateSlipTotals($masterSlip);
            });

            Log::info('[MasterSlip] Match added successfully', [
                'master_slip_id' => $masterSlip->id,
                'match_id'       => $match->id,
                'market'         => $matchMarket->market->name,
                'selection'      => $outcome->label,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Match added successfully',
                'data'    => $masterSlip->load('matches'),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::warning('[MasterSlip] Resource not found when adding match', [
                'master_slip_id' => $masterSlipId,
                'request_data'   => $validatedRequest,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The requested resource was not found',
            ], 404);

        } catch (\Illuminate\Validation\ValidationException $e) {
            // Re-throw validation exceptions to let Laravel handle them properly
            throw $e;

        } catch (\Exception $e) {
            Log::error('[MasterSlip] Failed to add match to slip', [
                'master_slip_id' => $masterSlipId,
                'request_data'   => $validatedRequest,
                'error'          => $e->getMessage(),
                'trace'          => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to add match to slip. Please try again.',
            ], 500);
        }
    }

    /**
     * Prepare match data for ML engine.
     *
     * Legacy endpoint - loads master slip with all required relationships
     * for ML processing.
     *
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function prepareMatchDataForML(int $masterSlipId): JsonResponse
    {
        // Dispatch the job to prepare ML match data
        $match = MasterSlip::with([
            'matches' => function ($query) {
                $query->with([
                    'homeTeam' => function ($teamQuery) {
                        $teamQuery->with(['leaguePosition', 'statistics']);
                    },
                    'awayTeam' => function ($teamQuery) {
                        $teamQuery->with(['leaguePosition', 'statistics']);
                    },
                    'league',
                    'competition',
                    'season',
                    'venue',
                    'referee',
                    'weather',
                    'markets'  => function ($marketQuery) {
                        $marketQuery->with([
                            'outcomes',
                            'marketType',
                        ]);
                    },
                ]);
            },
            'riskProfile',
        ])->find($masterSlipId);

        return response()->json([
            'success'    => true,
            'masterslip' => $match,
        ]);
    }

    /**
     * Get team form data using team ID.
     *
     * Legacy endpoint - retrieves team form information.
     *
     * @param int $teamId
     * @return JsonResponse
     */
    public function teamFormData(int $teamId): JsonResponse
    {
        $teamform = Team_Form::where('team_id', $teamId)
            ->select([
                '*',
            ])
            ->selectRaw('
                team_id_old_od,
                team_old_id,
                match_id_old_od,
                venue_old_old
            ')
            ->first();

        return response()->json([
            'success' => true,
            'team'    => $teamform,
        ]);
    }

    /**
     * Insert temporary form data for testing.
     *
     * Legacy endpoint - creates or updates temporary team form data.
     *
     * @param int $id
     * @return bool
     */
    public function insertTemporaryForm(int $id)
    {
        $result = DB::table('team_forms')->updateOrInsert(
            ['team_id' => $id],
            [
                'league_position' => random_int(3, 7),
                'points'          => random_int(18, 50),
                'updated_at'      => now(),
                'created_at'      => now(),
            ]
        );

        return $result;
    }

    /**
     * Delete all generated slips for a master slip.
     *
     * Removes all generated slips and resets master slip status.
     *
     * @param string|int $masterSlipId
     * @return JsonResponse
     */
    public function deleteGeneratedSlips($masterSlipId)
    {
        Log::info('🗑️ Deleting all generated slips for master slip', [
            'master_slip_id' => $masterSlipId,
        ]);

        try {
            // Find the master slip first
            $masterSlip = MasterSlip::find($masterSlipId);

            if (! $masterSlip) {
                Log::warning('❌ Master slip not found for deletion', [
                    'master_slip_id' => $masterSlipId,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found',
                ], 404);
            }

            // Get count before deletion for logging
            $generatedSlipsCount = $masterSlip->generatedSlips()->count();

            // Delete all generated slips related to this master slip
            $deletedCount = $masterSlip->generatedSlips()->delete();

            // Update master slip status to show no generated slips
            $masterSlip->update([
                'total_generated_slips' => 0,
                'failed_slips_count'    => 0,
                'engine_version'        => null,
                'status'                => 'draft',
                'engine_status'         => 'pending',
            ]);

            Log::info('✅ All generated slips deleted', [
                'master_slip_id' => $masterSlipId,
                'deleted_count'  => $deletedCount,
                'previous_count' => $generatedSlipsCount,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted all {$deletedCount} generated slips",
                'deleted_count'  => $deletedCount,
                'master_slip_id' => $masterSlipId,
            ]);

        } catch (\Exception $e) {
            Log::error('💥 Failed to delete generated slips', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete generated slips',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Delete all optimized slips for a master slip.
     *
     * Removes all phase-two optimized slips and resets status.
     *
     * @param string|int $masterSlipId
     * @return JsonResponse
     */
    public function deleteOptimizedSlips($masterSlipId)
    {
        Log::info('🗑️ Deleting all optimized slips for master slip', [
            'master_slip_id' => $masterSlipId,
        ]);

        try {
            // Find the master slip first
            $masterSlip = MasterSlip::find($masterSlipId);

            if (! $masterSlip) {
                Log::warning('❌ Master slip not found for deletion', [
                    'master_slip_id' => $masterSlipId,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found',
                ], 404);
            }

            // Get count before deletion for logging
            $generatedSlipsCount = $masterSlip->optimizedSlips()->count();

            // Delete all generated slips related to this master slip
            $deletedCount = $masterSlip->optimizedSlips()->delete();

            // Update master slip status to show no generated slips
            $masterSlip->update([
                'total_generated_slips' => 0,
                'failed_slips_count'    => 0,
                'engine_version'        => null,
                'status'                => 'draft',
                'phase_two_status'      => '',
            ]);

            Log::info('✅ All optimized slips deleted', [
                'master_slip_id' => $masterSlipId,
                'deleted_count'  => $deletedCount,
                'previous_count' => $generatedSlipsCount,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Successfully deleted all {$deletedCount} generated slips",
                'deleted_count'  => $deletedCount,
                'master_slip_id' => $masterSlipId,
            ]);

        } catch (\Exception $e) {
            Log::error('💥 Failed to delete generated slips', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete generated slips',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Trigger phase two optimization.
     *
     * Dispatches job for phase-two portfolio optimization.
     *
     * @param string|int $masterSlipId
     * @return JsonResponse
     */
    public function triggerPhaseTwo($masterSlipId)
    {
        $masterSlip = MasterSlip::findOrFail($masterSlipId);

        // Dispatch job directly
        SendGeneratedSlipsToPhaseTwo::dispatch($masterSlipId);

        // Update status
        $masterSlip->update([
            'phase_two_status'    => 'queued',
            'phase_two_queued_at' => now(),
        ]);

        return response()->json(['message' => 'Phase 2 job queued']);
    }

    /**
     * Get master slip details.
     *
     * Retrieves basic master slip information.
     *
     * @param string|int $masterSlipId
     * @return JsonResponse
     */
    public function getMasterSlip($masterSlipId)
    {
        try {
            $masterSlip = MasterSlip::find($masterSlipId);

            if (! $masterSlip) {
                Log::warning('Master slip not found', ['master_slip_id' => $masterSlipId]);
                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data'    => [
                    'id'               => $masterSlip->id,
                    'name'             => $masterSlip->name,
                    'status'           => $masterSlip->status,
                    'resolution_state' => $masterSlip->resolution_state,
                    'resolved_at'      => $masterSlip->resolved_at,
                    'stake'            => (float) $masterSlip->stake,
                    'currency'         => $masterSlip->currency,
                    'created_at'       => $masterSlip->created_at,
                    'updated_at'       => $masterSlip->updated_at,
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to get master slip', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve master slip',
            ], 500);
        }
    }

    /**
     * Simulate bet placement and produce placement-ready slips.
     *
     * This endpoint is a STRICT UI CONTRACT.
     * Any malformed slip is skipped, never patched.
     *
     * @param Request $request
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function simulateBetPlacement(Request $request, int $masterSlipId)
    {
        Log::info('📤 Placement slips requested', [
            'master_slip_id' => $masterSlipId,
        ]);

        $masterSlip = MasterSlip::with([
            'generatedSlips.legs.match',
        ])->find($masterSlipId);

        if (! $masterSlip) {
            return response()->json([
                'error' => 'Master slip not found',
            ], 404);
        }

        $normalizedSlips = [];

        foreach ($masterSlip->generatedSlips as $slip) {

            // ❌ Hard guard: never emit malformed slips
            if (
                ! $slip->slip_id ||
                ! $slip->stake ||
                ! $slip->total_odds ||
                $slip->legs->isEmpty()
            ) {
                Log::warning('⚠️ Skipping malformed slip', [
                    'slip_id'        => $slip->slip_id,
                    'master_slip_id' => $masterSlipId,
                ]);
                continue;
            }

            // Normalize confidence (raw form preserved)
            $rawConfidence = $slip->confidence_score ?? 0;
            $confidencePct = $rawConfidence <= 1
                ? round($rawConfidence * 100)
                : round($rawConfidence);

            $normalizedSlips[] = [
                // 🔑 Canonical identity
                'slip_id'          => (string) $slip->slip_id,
                'master_slip_id'   => $masterSlip->id,

                // 📊 Confidence
                'confidence_score' => $rawConfidence,

                // 💰 Financials
                'total_odds'       => (float) $slip->total_odds,
                'stake'            => (float) $slip->stake,
                'estimated_return' => round(
                    $slip->stake * $slip->total_odds,
                    2
                ),

                // 🎯 Risk & coverage metadata
                'risk_category'    => $slip->risk_level ?? 'Medium',
                'diversity_score'  => $slip->diversity_score ?? null,

                // 🏟️ Legs
                'legs'             => $slip->legs->map(function ($leg) {
                    return [
                        'match_id'  => (int) $leg->match_id,
                        'home_team' => optional($leg->match)->home_team,
                        'away_team' => optional($leg->match)->away_team,
                        'market'    => $leg->market,
                        'selection' => $leg->selection,
                        'odds'      => (float) $leg->odds,
                    ];
                })->values(),

                // ⏱️ Temporal ordering
                'created_at'       => $slip->created_at->toISOString(),
            ];
        }

        // 🔄 Sort slips by total_odds in ascending order (least to highest)
        usort($normalizedSlips, function ($a, $b) {
            return $a['total_odds'] <=> $b['total_odds'];
        });

        return response()->json([
            'master_slip_id' => $masterSlip->id,
            'engine_version' => config('engine.version', '3.0.1'),
            'generated_at'   => now()->toISOString(),
            'slips'          => $normalizedSlips,
        ]);
    }

    /**
     * Simulate single slip placement.
     *
     * Returns the first generated slip for placement simulation.
     *
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function simulateSlipPlacement(int $masterSlipId): JsonResponse
    {
        $slips = GeneratedSlip::query()
            ->where('master_slip_id', $masterSlipId)
            ->with([
                'legs.match',
            ])
            ->get();

        if ($slips->isEmpty()) {
            return response()->json([
                'error' => 'No generated slips found for this master slip ID',
            ], 404);
        }

        /**
         * For now, we simulate ONE slip at a time.
         * If later you want batch simulation, this structure can be wrapped.
         */
        $slip = $slips->first();

        $normalized = [
            'slip' => [
                'slip_id'        => $slip->slip_id,
                'master_slip_id' => $slip->master_slip_id,
                'stake'          => (float) $slip->stake,
                'legs'           => [],
            ],
        ];

        foreach ($slip->legs as $leg) {
            if (! $leg->match) {
                continue; // hard safety: skip malformed legs
            }

            $normalized['slip']['legs'][] = [
                'match_id'  => $leg->match_id,
                'home_team' => $leg->match->home_team,
                'away_team' => $leg->match->away_team,
                'market'    => $leg->market,
                'selection' => $leg->selection,
                'odds'      => $leg->odds !== null ? (float) $leg->odds : null,
            ];
        }

        return response()->json($normalized);
    }

    /**
     * Get placement slips for UI.
     *
     * Returns all generated slips formatted for the placement engine UI.
     *
     * @param int $masterSlipId
     * @return JsonResponse
     */
    public function getPlacementSlips(int $masterSlipId)
    {
        // Ensure master slip exists (safe fail)
        $masterSlip = MasterSlip::findOrFail($masterSlipId);

        // Fetch generated slips with legs + matches
        $slips = GeneratedSlip::query()
            ->where('master_slip_id', $masterSlip->id)
            ->with([
                'legs.match' => function ($q) {
                    $q->select('id', 'home_team', 'away_team');
                },
            ])
            ->orderByDesc('confidence_score')
            ->orderByDesc('total_odds')
            ->orderBy('id')
            ->get();

        $mappedSlips = $slips->map(function ($slip) use ($masterSlip) {
            return [
                'slip_id'          => (string) $slip->slip_id,
                'master_slip_id'   => (int) $slip->master_slip_id,
                'confidence_score' => (string) $slip->confidence_score,
                'total_odds'       => (float) $slip->total_odds,
                'stake'            => (float) $slip->stake,
                'estimated_return' => (float) $slip->estimated_return,
                'risk_category'    => strtolower($slip->risk_category),
                'diversity_score'  => $slip->diversity_score !== null
                    ? (float) $slip->diversity_score
                    : null,
                'created_at'       => optional($slip->created_at)->toISOString(),

                'legs'             => $slip->legs->map(function ($leg) {
                    return [
                        'match_id'  => (int) $leg->match_id,
                        'home_team' => (string) optional($leg->match)->home_team,
                        'away_team' => (string) optional($leg->match)->away_team,
                        'market'    => (string) $leg->market,
                        'selection' => (string) $leg->selection,
                        'odds'      => (float) $leg->odds,
                    ];
                })->values(),
            ];
        })->values();

        return response()->json([
            'master_slip_id' => (int) $masterSlip->id,
            'engine_version' => config('app.engine_version', 'v1'),
            'generated_at'   => now()->toISOString(),
            'slips'          => $mappedSlips,
        ], 200);
    }

    // ==================================================================================
    // PRIVATE HELPER METHODS (from refactored version)
    // ==================================================================================

    /**
     * Attach a match to the master slip with complete snapshot data.
     *
     * CRITICAL: This method populates the pivot table with:
     * - market: The market name (e.g., "Match Result", "Over/Under 2.5")
     * - selection: The chosen outcome (e.g., "Home", "Over 2.5")
     * - odds: The odds value
     * - match_data: Complete snapshot of ALL markets and outcomes
     *
     * This ensures the ML engine has everything it needs.
     *
     * @param MasterSlip $masterSlip
     * @param MatchModel $match
     * @param MatchMarket $matchMarket
     * @param mixed $outcome
     * @return void
     */
    private function attachMatchToSlip(
        MasterSlip $masterSlip,
        MatchModel $match,
        MatchMarket $matchMarket,
        $outcome
    ): void {
        // Validate that we have all required data
        $this->validateMarketData($matchMarket, $outcome);

        // Build the complete market snapshot
        $matchDataSnapshot = $this->buildMatchDataSnapshot($match, $matchMarket);

        // Build the selected market details
        $selectedMarketSnapshot = $this->buildSelectedMarketSnapshot($matchMarket, $outcome);

        // CRITICAL: Attach with ALL required pivot fields
        $masterSlip->matches()->attach($match->id, [
                                                             // === REQUIRED FOR ML ENGINE ===
            'market'          => $matchMarket->market->name, // ← CRITICAL: Market name
            'selection'       => $outcome->label,            // ← CRITICAL: Selected outcome
            'odds'            => (float) $outcome->odds,     // ← CRITICAL: Odds value

            // === SNAPSHOT DATA ===
            'selected_market' => $selectedMarketSnapshot,
            'markets'         => $this->buildAllMarketsSnapshot($match),
            'match_data'      => $matchDataSnapshot,

            // === TIMESTAMPS ===
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        Log::debug('[MasterSlip] Match attached to pivot table', [
            'master_slip_id' => $masterSlip->id,
            'match_id'       => $match->id,
            'market'         => $matchMarket->market->name,
            'selection'      => $outcome->label,
            'odds'           => $outcome->odds,
            'has_match_data' => ! empty($matchDataSnapshot),
        ]);
    }

    /**
     * Validate that we have all required market data before attaching.
     *
     * @param MatchMarket $matchMarket
     * @param mixed $outcome
     * @return void
     * @throws \RuntimeException
     */
    private function validateMarketData(MatchMarket $matchMarket, $outcome): void
    {
        // Validate market exists and has required fields
        if (! $matchMarket->market) {
            throw new \RuntimeException("MatchMarket #{$matchMarket->id} has no associated market");
        }

        if (empty($matchMarket->market->name)) {
            throw new \RuntimeException("Market #{$matchMarket->market->id} has no name");
        }

        // Validate outcome has required fields
        if (empty($outcome->label)) {
            throw new \RuntimeException("Outcome has no label");
        }

        if (! isset($outcome->odds)) {
            throw new \RuntimeException("Outcome has no odds");
        }

        Log::debug('[MasterSlip] Market data validation passed', [
            'market_id'     => $matchMarket->market->id,
            'market_name'   => $matchMarket->market->name,
            'outcome_label' => $outcome->label,
        ]);
    }

    /**
     * Build a complete snapshot of the selected market and outcome.
     *
     * @param MatchMarket $matchMarket
     * @param mixed $outcome
     * @return array
     */
    private function buildSelectedMarketSnapshot(MatchMarket $matchMarket, $outcome): array
    {
        return [
            'match_market_id'  => $matchMarket->id,
            'market_id'        => $matchMarket->market->id,
            'market_code'      => $matchMarket->market->code ?? $this->generateMarketCode($matchMarket->market->name),
            'market_name'      => $matchMarket->market->name,
            'market_type'      => $matchMarket->market->market_type ?? 'standard',
            'selected_outcome' => [
                'outcome_id'  => $outcome->id,
                'outcome_key' => $outcome->outcome_key ?? $outcome->outcome,
                'label'       => $outcome->label,
                'odds'        => (float) $outcome->odds,
                'sort_order'  => $outcome->sort_order ?? 0,
            ],
        ];
    }

    /**
     * Build snapshot of ALL available markets for this match.
     *
     * @param MatchModel $match
     * @return array
     */
    private function buildAllMarketsSnapshot(MatchModel $match): array
    {
        if (! $match->relationLoaded('matchMarkets')) {
            $match->load(['matchMarkets.market', 'matchMarkets.outcomes']);
        }

        $marketsSnapshot = [];

        foreach ($match->matchMarkets as $mm) {
            if (! $mm->market) {
                continue; // Skip markets without a valid market relationship
            }

            // Build outcomes for this market
            $outcomes = $this->buildOutcomesSnapshot($mm);

            $marketsSnapshot[] = [
                'match_market_id' => $mm->id,
                'market_id'       => $mm->market->id,
                'market_code'     => $mm->market->code ?? $this->generateMarketCode($mm->market->name),
                'market_name'     => $mm->market->name,
                'market_type'     => $mm->market->market_type ?? 'standard',
                'outcomes'        => $outcomes,
            ];
        }

        Log::debug('[MasterSlip] Built markets snapshot', [
            'match_id'       => $match->id,
            'markets_count'  => count($marketsSnapshot),
            'total_outcomes' => collect($marketsSnapshot)->sum(fn($m) => count($m['outcomes'])),
        ]);

        return $marketsSnapshot;
    }

    /**
     * Build match data snapshot with team and timing information.
     *
     * @param MatchModel $match
     * @param MatchMarket $matchMarket
     * @return array
     */
    private function buildMatchDataSnapshot(MatchModel $match, MatchMarket $matchMarket): array
    {
        return [
            'match_id'    => $match->id,
            'league'      => $match->league,
            'kickoff'     => $match->match_date?->toIso8601String() ?? $match->match_date,
            'home_team'   => $match->homeTeam?->name ?? $match->home_team,
            'away_team'   => $match->awayTeam?->name ?? $match->away_team,
            'sport'       => $match->sport ?? 'football',
            'market_id'   => $matchMarket->market->id,
            'market_code' => $matchMarket->market->code ?? $this->generateMarketCode($matchMarket->market->name),
            'market_type' => $matchMarket->market->market_type ?? 'standard',
            // Include outcomes in match_data for ML engine
            'outcomes'    => $this->buildOutcomesSnapshot($matchMarket),
        ];
    }

    /**
     * Build outcomes snapshot for a specific match market.
     *
     * @param MatchMarket $matchMarket
     * @return array
     */
    private function buildOutcomesSnapshot(MatchMarket $matchMarket): array
    {
        if (! $matchMarket->relationLoaded('outcomes')) {
            $matchMarket->load('outcomes');
        }

        $outcomes = [];

        foreach ($matchMarket->outcomes as $outcome) {
            $outcomes[] = [
                'outcome_id' => $outcome->id,
                'outcome'    => $outcome->outcome_key ?? $outcome->outcome,
                'label'      => $outcome->label,
                'odds'       => (float) $outcome->odds,
                'sort_order' => $outcome->sort_order ?? 0,
                'is_default' => $outcome->is_default ?? false,
            ];
        }

        return $outcomes;
    }

    /**
     * Generate a market code from market name.
     *
     * @param string $marketName
     * @return string
     */
    private function generateMarketCode(string $marketName): string
    {
        $code = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '_', $marketName));

        if (strlen($code) > 50) {
            $code = substr($code, 0, 50);
        }

        return $code ?: 'UNKNOWN';
    }

    /**
     * Load master slip with error handling.
     *
     * @param string $masterSlipId
     * @return MasterSlip
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function loadMasterSlip(string $masterSlipId): MasterSlip
    {
        $masterSlip = MasterSlip::findOrFail($masterSlipId);

        Log::debug('[MasterSlip] Loaded master slip', [
            'master_slip_id' => $masterSlip->id,
            'status'         => $masterSlip->status,
        ]);

        return $masterSlip;
    }

    /**
     * Validate that match is not already in the slip.
     *
     * @param MasterSlip $masterSlip
     * @param int $matchId
     * @return void
     * @throws \Illuminate\Validation\ValidationException
     */
    private function validateNoDuplicateMatch(MasterSlip $masterSlip, int $matchId): void
    {
        if ($masterSlip->matches()->where('match_id', $matchId)->exists()) {
            Log::warning('[MasterSlip] Duplicate match detected', [
                'master_slip_id' => $masterSlip->id,
                'match_id'       => $matchId,
            ]);

            throw \Illuminate\Validation\ValidationException::withMessages([
                'match_id' => ['This match is already in the slip'],
            ]);
        }
    }

    /**
     * Load match with all required relationships.
     *
     * @param int $matchId
     * @return MatchModel
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function loadMatchWithContext(int $matchId): MatchModel
    {
        $match = MatchModel::with([
            'homeTeam',
            'awayTeam',
            'matchMarkets.market',
            'matchMarkets.outcomes',
        ])->findOrFail($matchId);

        Log::debug('[MasterSlip] Loaded match with context', [
            'match_id'      => $match->id,
            'markets_count' => $match->matchMarkets->count(),
        ]);

        return $match;
    }

    /**
     * Find and validate a specific match market.
     *
     * @param int $matchMarketId
     * @param int $matchId
     * @return MatchMarket
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function findMatchMarket(int $matchMarketId, int $matchId): MatchMarket
    {
        $matchMarket = MatchMarket::with(['market', 'outcomes'])
            ->where('id', $matchMarketId)
            ->where('match_id', $matchId)
            ->firstOrFail();

        Log::debug('[MasterSlip] Found match market', [
            'match_market_id' => $matchMarket->id,
            'market_name'     => $matchMarket->market->name ?? 'unknown',
            'outcomes_count'  => $matchMarket->outcomes->count(),
        ]);

        return $matchMarket;
    }

    /**
     * Find a match market by market name (e.g., "1x2", "over_under").
     *
     * This method searches for a market by its name, handling various naming conventions:
     * - Exact match (case-insensitive)
     * - Normalized match (spaces, hyphens, underscores treated equally)
     * - Common aliases (e.g., "1x2" = "match_result" = "Match Result")
     *
     * @param MatchModel $match
     * @param string $marketName
     * @return MatchMarket
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function findMatchMarketByName(MatchModel $match, string $marketName): MatchMarket
    {
        if (! $match->relationLoaded('matchMarkets')) {
            $match->load(['matchMarkets.market', 'matchMarkets.outcomes']);
        }

        // Normalize the search term
        $normalizedSearch = $this->normalizeMarketName($marketName);

        // Try to find by exact name first (case-insensitive)
        foreach ($match->matchMarkets as $matchMarket) {
            if (! $matchMarket->market) {
                continue;
            }

            $marketNameNormalized = $this->normalizeMarketName($matchMarket->market->name);

            // Check exact match
            if ($marketNameNormalized === $normalizedSearch) {
                Log::debug('[MasterSlip] Found market by exact name', [
                    'search' => $marketName,
                    'found'  => $matchMarket->market->name,
                ]);
                return $matchMarket;
            }

            // Check common aliases
            if ($this->isMarketAlias($normalizedSearch, $marketNameNormalized)) {
                Log::debug('[MasterSlip] Found market by alias', [
                    'search' => $marketName,
                    'found'  => $matchMarket->market->name,
                ]);
                return $matchMarket;
            }
        }

        // If not found, throw exception
        Log::error('[MasterSlip] Market not found', [
            'match_id'          => $match->id,
            'market_name'       => $marketName,
            'available_markets' => $match->matchMarkets->pluck('market.name')->toArray(),
        ]);

        throw new \Illuminate\Database\Eloquent\ModelNotFoundException(
            "Market '{$marketName}' not found for match {$match->id}"
        );
    }

    /**
     * Find outcome by selection name (e.g., "Home", "Over 2.5", "Odd").
     *
     * This method searches MatchMarketOutcome records which have:
     * - outcome: the key (e.g., "odd", "even", "home", "away", "draw")
     * - label: display text (e.g., "Odd", "Even", "Home Win", "Away Win", "Draw")
     * - outcome_key: optional legacy field
     *
     * Matching strategy:
     * 1. Exact label match (case-insensitive)
     * 2. Exact outcome match (case-insensitive)
     * 3. Normalized label match
     * 4. Normalized outcome match
     * 5. Common aliases
     *
     * @param MatchMarket $matchMarket
     * @param string $selection
     * @return MatchMarketOutcome
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function findOutcomeBySelection(MatchMarket $matchMarket, string $selection)
    {
        if (! $matchMarket->relationLoaded('outcomes')) {
            $matchMarket->load('outcomes');
        }

        $normalizedSearch = $this->normalizeSelection($selection);

        Log::debug('[MasterSlip] Searching for outcome', [
            'match_market_id'    => $matchMarket->id,
            'selection'          => $selection,
            'normalized_search'  => $normalizedSearch,
            'available_outcomes' => $matchMarket->outcomes->map(function ($o) {
                return [
                    'outcome'     => $o->outcome,
                    'label'       => $o->label,
                    'outcome_key' => $o->outcome_key ?? null,
                ];
            })->toArray(),
        ]);

        foreach ($matchMarket->outcomes as $outcome) {
            // Strategy 1: Exact label match (case-insensitive)
            if (strcasecmp($outcome->label, $selection) === 0) {
                Log::debug('[MasterSlip] Found by exact label match', [
                    'search'        => $selection,
                    'found_label'   => $outcome->label,
                    'found_outcome' => $outcome->outcome,
                ]);
                return $outcome;
            }

            // Strategy 2: Exact outcome key match (case-insensitive)
            if (strcasecmp($outcome->outcome, $selection) === 0) {
                Log::debug('[MasterSlip] Found by exact outcome match', [
                    'search'        => $selection,
                    'found_outcome' => $outcome->outcome,
                    'found_label'   => $outcome->label,
                ]);
                return $outcome;
            }

            // Strategy 3: Exact outcome_key match (if field exists)
            if (! empty($outcome->outcome_key) && strcasecmp($outcome->outcome_key, $selection) === 0) {
                Log::debug('[MasterSlip] Found by outcome_key match', [
                    'search'            => $selection,
                    'found_outcome_key' => $outcome->outcome_key,
                    'found_label'       => $outcome->label,
                ]);
                return $outcome;
            }
        }

        // Strategy 4: Normalized matching
        foreach ($matchMarket->outcomes as $outcome) {
            $normalizedLabel   = $this->normalizeSelection($outcome->label);
            $normalizedOutcome = $this->normalizeSelection($outcome->outcome);

            if ($normalizedLabel === $normalizedSearch) {
                Log::debug('[MasterSlip] Found by normalized label', [
                    'search'      => $selection,
                    'found_label' => $outcome->label,
                ]);
                return $outcome;
            }

            if ($normalizedOutcome === $normalizedSearch) {
                Log::debug('[MasterSlip] Found by normalized outcome', [
                    'search'        => $selection,
                    'found_outcome' => $outcome->outcome,
                ]);
                return $outcome;
            }

            // Check outcome_key if it exists
            if (! empty($outcome->outcome_key)) {
                $normalizedOutcomeKey = $this->normalizeSelection($outcome->outcome_key);
                if ($normalizedOutcomeKey === $normalizedSearch) {
                    Log::debug('[MasterSlip] Found by normalized outcome_key', [
                        'search'            => $selection,
                        'found_outcome_key' => $outcome->outcome_key,
                    ]);
                    return $outcome;
                }
            }
        }

        // Strategy 5: Alias matching
        foreach ($matchMarket->outcomes as $outcome) {
            $normalizedLabel   = $this->normalizeSelection($outcome->label);
            $normalizedOutcome = $this->normalizeSelection($outcome->outcome);

            if ($this->isSelectionAlias($normalizedSearch, $normalizedLabel) ||
                $this->isSelectionAlias($normalizedSearch, $normalizedOutcome)) {
                Log::debug('[MasterSlip] Found by alias', [
                    'search'        => $selection,
                    'found_label'   => $outcome->label,
                    'found_outcome' => $outcome->outcome,
                ]);
                return $outcome;
            }
        }

        // If not found, log available outcomes and throw exception
        Log::error('[MasterSlip] Outcome not found', [
            'match_market_id'    => $matchMarket->id,
            'market_name'        => $matchMarket->market->name ?? 'unknown',
            'selection'          => $selection,
            'normalized_search'  => $normalizedSearch,
            'available_outcomes' => $matchMarket->outcomes->map(function ($o) {
                return [
                    'id'          => $o->id,
                    'outcome'     => $o->outcome,
                    'label'       => $o->label,
                    'outcome_key' => $o->outcome_key ?? 'null',
                ];
            })->toArray(),
        ]);

        throw new \Illuminate\Database\Eloquent\ModelNotFoundException(
            "Outcome '{$selection}' not found in market '{$matchMarket->market->name}'. " .
            "Available options: " . $matchMarket->outcomes->pluck('label')->implode(', ')
        );
    }

    /**
     * Normalize market name for comparison.
     *
     * @param string $name
     * @return string
     */
    private function normalizeMarketName(string $name): string
    {
        return strtolower(preg_replace('/[\s\-_]+/', '', $name));
    }

    /**
     * Normalize selection name for comparison.
     *
     * @param string $selection
     * @return string
     */
    private function normalizeSelection(string $selection): string
    {
        return strtolower(trim($selection));
    }

    /**
     * Check if two market names are aliases of each other.
     *
     * Supports common betting market aliases based on your database structure.
     *
     * @param string $search
     * @param string $target
     * @return bool
     */
    private function isMarketAlias(string $search, string $target): bool
    {
        $aliases = [
            // 1X2 / Match Result
            ['1x2', 'matchresult', 'match_result', 'fulltime', 'fulltimeresult', 'ft', 'ftresult', 'match winner', 'matchwinner'],

            // Over/Under Goals
            ['overunder', 'over_under', 'totals', 'goals', 'total_goals', 'totalgoals', 'ou'],

            // Both Teams to Score
            ['btts', 'bothteamstoscore', 'both_teams_to_score', 'gg', 'goalsgoals', 'both teams score', 'bothteamsscore'],

            // Double Chance
            ['doublechance', 'double_chance', 'dc'],

            // Correct Score
            ['correctscore', 'correct_score', 'cs', 'exact_score', 'exactscore'],

            // Handicap
            ['handicap', 'asian_handicap', 'asianhandicap', 'ah', 'european_handicap', 'europeanhandicap', 'eh'],

            // Halftime Result
            ['halftimeresult', 'halftime_result', 'ht', 'htresult', 'half_time', 'halftime'],

            // Odd/Even
            ['oddeven', 'odd_even', 'oe', 'odd/even'],

            // Halftime/Fulltime
            ['htft', 'ht_ft', 'halftime_fulltime', 'halftimefulltime', 'half time full time'],

            // First/Last Goal
            ['firstgoal', 'first_goal', 'lastgoal', 'last_goal'],

            // Clean Sheet
            ['cleansheet', 'clean_sheet', 'cs_home', 'cs_away'],

            // Win to Nil
            ['wintonil', 'win_to_nil', 'wtn'],

            // Draw No Bet
            ['drawnob et', 'draw_no_bet', 'dnb'],
        ];

        foreach ($aliases as $group) {
            if (in_array($search, $group) && in_array($target, $group)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if two selections are aliases of each other.
     *
     * Supports common betting outcome aliases based on your database structure.
     *
     * @param string $search
     * @param string $target
     * @return bool
     */
    private function isSelectionAlias(string $search, string $target): bool
    {
        $aliases = [
            // Home wins
            ['home', '1', 'home_win', 'homewin', 'h', 'home win'],

            // Draw
            ['draw', 'x', 'tie', 'd'],

            // Away wins
            ['away', '2', 'away_win', 'awaywin', 'a', 'away win'],

            // Yes/No (BTTS, etc.)
            ['yes', 'y', 'true', 'both', 'gg', 'both_teams_score'],
            ['no', 'n', 'false', 'none'],

            // Over/Under
            ['over', 'o', 'over2.5', 'over 2.5', 'over_2_5'],
            ['under', 'u', 'under2.5', 'under 2.5', 'under_2_5'],
            ['over1.5', 'over 1.5', 'over_1_5'],
            ['under1.5', 'under 1.5', 'under_1_5'],
            ['over3.5', 'over 3.5', 'over_3_5'],
            ['under3.5', 'under 3.5', 'under_3_5'],

            // Odd/Even
            ['odd', 'o', 'odds'],
            ['even', 'e', 'evens'],

            // Win/Lose (moneyline)
            ['win', 'w', 'winner'],
            ['lose', 'l', 'loss', 'loser'],

            // Double Chance
            ['1x', 'home_or_draw', 'homeordraw', 'home or draw'],
            ['12', 'home_or_away', 'homeoraway', 'home or away'],
            ['x2', 'draw_or_away', 'draworaway', 'draw or away'],
        ];

        foreach ($aliases as $group) {
            if (in_array($search, $group) && in_array($target, $group)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find and validate a specific market outcome.
     *
     * @param MatchMarket $matchMarket
     * @param string $outcomeKey
     * @return mixed
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    private function findMarketOutcome(MatchMarket $matchMarket, string $outcomeKey)
    {
        $outcome = $matchMarket->outcomes()
            ->where('outcome_key', $outcomeKey)
            ->orWhere('outcome', $outcomeKey)
            ->firstOrFail();

        Log::debug('[MasterSlip] Found outcome', [
            'outcome_key'   => $outcomeKey,
            'outcome_label' => $outcome->label,
            'odds'          => $outcome->odds,
        ]);

        return $outcome;
    }

    /**
     * Update slip totals (stake, potential payout, etc.).
     *
     * @param MasterSlip $masterSlip
     * @return void
     */
    private function updateSlipTotals(MasterSlip $masterSlip): void
    {
        // Reload matches to get fresh data
        $masterSlip->load('matches');

        // Calculate cumulative odds
        $cumulativeOdds = $masterSlip->matches->reduce(function ($carry, $match) {
            return $carry * ($match->pivot->odds ?? 1.0);
        }, 1.0);

        // Update master slip
        $masterSlip->update([
            'match_count'      => $masterSlip->matches->count(),
            'total_odds'       => round($cumulativeOdds, 2),
            'potential_payout' => round($masterSlip->stake * $cumulativeOdds, 2),
            'estimated_payout' => round($masterSlip->stake * $cumulativeOdds, 2),
        ]);

        Log::debug('[MasterSlip] Updated slip totals', [
            'master_slip_id'   => $masterSlip->id,
            'match_count'      => $masterSlip->match_count,
            'total_odds'       => $masterSlip->total_odds,
            'potential_payout' => $masterSlip->potential_payout,
        ]);
    }

    /**
     * Normalize and sanitize the payload.
     *
     * This method:
     * - Converts match_id to integer
     * - Trims and lowercases market names for matching
     * - Trims selection names
     * - Ensures currency is uppercase
     * - Sets default values
     * - Removes any extra whitespace
     *
     * @param array $payload
     * @return array
     */
    private function normalizePayload(array $payload): array
    {
        return [
            'stake'    => (float) $payload['stake'],
            'currency' => strtoupper(trim($payload['currency'] ?? 'USD')),
            'name'     => trim($payload['name'] ?? 'Untitled Slip'),
            'matches'  => array_map(function ($match) {
                return [
                    // Convert match_id to integer
                    'match_id'    => (int) $match['match_id'],

                    // Normalize market name (remove extra spaces, lowercase for matching)
                    'market'      => strtolower(trim(preg_replace('/\s+/', '_', $match['market']))),
                    'market_name' => trim($match['market_name'] ?? $match['market']),

                    // Trim selection but preserve case for initial matching
                    'selection'   => trim($match['selection']),

                    // Ensure odds is float
                    'odds'        => (float) $match['odds'],

                    // Optional metadata (preserved for logging/display)
                    'home_team'   => $match['home_team'] ?? null,
                    'away_team'   => $match['away_team'] ?? null,
                    'league'      => $match['league'] ?? null,
                    'match_date'  => $match['match_date'] ?? null,
                ];
            }, $payload['matches']),
        ];
    }
}
