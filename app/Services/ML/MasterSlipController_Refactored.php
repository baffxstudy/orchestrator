<?php

namespace App\Http\Controllers;

use App\Models\MasterSlip;
use App\Models\MatchModel;
use App\Models\MatchMarket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Master Slip Controller - Refactored Methods
 * 
 * This refactor ensures the pivot table (master_slip_matches) is properly
 * populated with ALL required fields including:
 * - market (the market name/type)
 * - selection (the chosen outcome)
 * - odds (the odds value)
 * - match_data (complete market and outcomes snapshot)
 */
class MasterSlipController extends Controller
{
    /**
     * Add a match to a master slip.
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
            'match_id' => 'required|integer|exists:matches,id',
            'match_market_id' => 'required|integer|exists:match_markets,id',
            'outcome_key' => 'required|string',
        ]);

        Log::info('[MasterSlip] Adding match to slip', [
            'master_slip_id' => $masterSlipId,
            'match_id' => $validatedRequest['match_id'],
            'match_market_id' => $validatedRequest['match_market_id'],
            'outcome_key' => $validatedRequest['outcome_key'],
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
                'match_id' => $match->id,
                'market' => $matchMarket->market->name,
                'selection' => $outcome->label,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Match added successfully',
                'data' => $masterSlip->load('matches'),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::warning('[MasterSlip] Resource not found when adding match', [
                'master_slip_id' => $masterSlipId,
                'request_data' => $validatedRequest,
                'error' => $e->getMessage(),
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
                'request_data' => $validatedRequest,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to add match to slip. Please try again.',
            ], 500);
        }
    }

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
            'market' => $matchMarket->market->name,  // ← CRITICAL: Market name
            'selection' => $outcome->label,           // ← CRITICAL: Selected outcome
            'odds' => (float) $outcome->odds,         // ← CRITICAL: Odds value

            // === SNAPSHOT DATA ===
            'selected_market' => $selectedMarketSnapshot,
            'markets' => $this->buildAllMarketsSnapshot($match),
            'match_data' => $matchDataSnapshot,

            // === TIMESTAMPS ===
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Log::debug('[MasterSlip] Match attached to pivot table', [
            'master_slip_id' => $masterSlip->id,
            'match_id' => $match->id,
            'market' => $matchMarket->market->name,
            'selection' => $outcome->label,
            'odds' => $outcome->odds,
            'has_match_data' => !empty($matchDataSnapshot),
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
        if (!$matchMarket->market) {
            throw new \RuntimeException("MatchMarket #{$matchMarket->id} has no associated market");
        }

        if (empty($matchMarket->market->name)) {
            throw new \RuntimeException("Market #{$matchMarket->market->id} has no name");
        }

        // Validate outcome has required fields
        if (empty($outcome->label)) {
            throw new \RuntimeException("Outcome has no label");
        }

        if (!isset($outcome->odds)) {
            throw new \RuntimeException("Outcome has no odds");
        }

        Log::debug('[MasterSlip] Market data validation passed', [
            'market_id' => $matchMarket->market->id,
            'market_name' => $matchMarket->market->name,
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
            'match_market_id' => $matchMarket->id,
            'market_id' => $matchMarket->market->id,
            'market_code' => $matchMarket->market->code ?? $this->generateMarketCode($matchMarket->market->name),
            'market_name' => $matchMarket->market->name,
            'market_type' => $matchMarket->market->market_type ?? 'standard',
            'outcome_key' => $outcome->outcome_key ?? $outcome->outcome ?? 'unknown',
            'outcome_label' => $outcome->label,
            'odds' => (float) $outcome->odds,
        ];
    }

    /**
     * Build a snapshot of ALL markets available for this match.
     * This gives the ML engine full context about all betting options.
     *
     * @param MatchModel $match
     * @return array
     */
    private function buildAllMarketsSnapshot(MatchModel $match): array
    {
        // Ensure match markets are loaded
        if (!$match->relationLoaded('matchMarkets')) {
            $match->load(['matchMarkets.market', 'matchMarkets.outcomes']);
        }

        $marketsSnapshot = [];

        foreach ($match->matchMarkets as $mm) {
            // Skip if market relationship is missing
            if (!$mm->market) {
                Log::warning('[MasterSlip] Skipping match market without market relationship', [
                    'match_market_id' => $mm->id,
                    'match_id' => $match->id,
                ]);
                continue;
            }

            // Build outcomes array
            $outcomes = [];
            if ($mm->relationLoaded('outcomes')) {
                foreach ($mm->outcomes as $outcome) {
                    $outcomes[] = [
                        'outcome_id' => $outcome->id,
                        'key' => $outcome->outcome_key ?? $outcome->outcome,
                        'label' => $outcome->label,
                        'odds' => (float) $outcome->odds,
                        'sort_order' => $outcome->sort_order ?? 0,
                        'is_default' => $outcome->is_default ?? false,
                    ];
                }
            }

            $marketsSnapshot[] = [
                'match_market_id' => $mm->id,
                'market_id' => $mm->market->id,
                'market_code' => $mm->market->code ?? $this->generateMarketCode($mm->market->name),
                'market_name' => $mm->market->name,
                'market_type' => $mm->market->market_type ?? 'standard',
                'outcomes' => $outcomes,
            ];
        }

        Log::debug('[MasterSlip] Built markets snapshot', [
            'match_id' => $match->id,
            'markets_count' => count($marketsSnapshot),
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
            'match_id' => $match->id,
            'league' => $match->league,
            'kickoff' => $match->match_date?->toIso8601String() ?? $match->match_date,
            'home_team' => $match->homeTeam?->name ?? $match->home_team,
            'away_team' => $match->awayTeam?->name ?? $match->away_team,
            'sport' => $match->sport ?? 'football',
            'market_id' => $matchMarket->market->id,
            'market_code' => $matchMarket->market->code ?? $this->generateMarketCode($matchMarket->market->name),
            'market_type' => $matchMarket->market->market_type ?? 'standard',
            // Include outcomes in match_data for ML engine
            'outcomes' => $this->buildOutcomesSnapshot($matchMarket),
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
        if (!$matchMarket->relationLoaded('outcomes')) {
            $matchMarket->load('outcomes');
        }

        $outcomes = [];

        foreach ($matchMarket->outcomes as $outcome) {
            $outcomes[] = [
                'outcome_id' => $outcome->id,
                'outcome' => $outcome->outcome_key ?? $outcome->outcome,
                'label' => $outcome->label,
                'odds' => (float) $outcome->odds,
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
            'status' => $masterSlip->status,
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
                'match_id' => $matchId,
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
            'match_id' => $match->id,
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
            'market_name' => $matchMarket->market->name ?? 'unknown',
            'outcomes_count' => $matchMarket->outcomes->count(),
        ]);

        return $matchMarket;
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
            'outcome_key' => $outcomeKey,
            'outcome_label' => $outcome->label,
            'odds' => $outcome->odds,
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
            'match_count' => $masterSlip->matches->count(),
            'total_odds' => round($cumulativeOdds, 2),
            'potential_payout' => round($masterSlip->stake * $cumulativeOdds, 2),
        ]);

        Log::debug('[MasterSlip] Updated slip totals', [
            'master_slip_id' => $masterSlip->id,
            'match_count' => $masterSlip->match_count,
            'total_odds' => $masterSlip->total_odds,
            'potential_payout' => $masterSlip->potential_payout,
        ]);
    }
}
