<?php

namespace App\Services\ML;

use App\Models\MasterSlip;
use App\Models\MatchModel;
use Illuminate\Support\Facades\Log;

/**
 * MLPayloadBuilder
 *
 * Transforms a MasterSlip with its matches into the exact JSON payload
 * structure required by the Python ML engine.
 *
 * Key differences from typical architecture:
 * - Markets are stored in the master_slip_matches pivot table
 * - The pivot's 'match_data' column contains the market information
 * - No separate matchMarkets relationship exists
 *
 * Responsibilities:
 * - Extract market data from pivot table
 * - Transform matches into ML-ready arrays
 * - Normalize market codes and types
 * - Cast and validate odds
 * - Handle edge cases gracefully
 * - Provide detailed logging throughout transformation
 */
class MLPayloadBuilder
{
    /**
     * Build the complete ML payload from a MasterSlip.
     *
     * @param MasterSlip $masterSlip Must have matches with pivot data loaded
     * @return array ML-ready payload structure
     */
    public function build(MasterSlip $masterSlip): array
    {
        Log::info('[MLPayloadBuilder] Building payload', [
            'master_slip_id' => $masterSlip->id,
            'match_count' => $masterSlip->matches->count(),
        ]);

        $matchesPayload = [];

        foreach ($masterSlip->matches as $match) {
            $matchPayload = $this->transformMatch($match);

            if ($matchPayload !== null) {
                $matchesPayload[] = $matchPayload;
            }
        }

        $payload = [
            'master_slip_id' => $masterSlip->id,
            'strategy' => $masterSlip->strategy ?? 'balanced',
            'stake' => (float) ($masterSlip->stake ?? 0.0),
            'currency' => $masterSlip->currency ?? 'USD',
            'matches' => $matchesPayload,
        ];

        Log::info('[MLPayloadBuilder] Payload built successfully', [
            'master_slip_id' => $masterSlip->id,
            'matches_included' => count($matchesPayload),
            'total_markets' => $this->countTotalMarkets($matchesPayload),
        ]);

        return $payload;
    }

    /**
     * Transform a single match into the ML payload format.
     * Reads market data from the pivot table.
     *
     * @param MatchModel $match
     * @return array|null Returns null if match has no valid markets
     */
    private function transformMatch(MatchModel $match): ?array
    {
        Log::info('[MLPayloadBuilder] Processing match', [
            'match_id' => $match->id,
            'home_team' => $match->home_team,
            'away_team' => $match->away_team,
        ]);

        // Extract market data from pivot
        $marketData = $this->extractMarketDataFromPivot($match);

        if (empty($marketData)) {
            Log::warning('[MLPayloadBuilder] Match has no markets, skipping', [
                'match_id' => $match->id,
                'pivot_market_data' => $match->pivot->match_data ?? null,
                'pivot_market' => $match->pivot->market ?? null,
                'pivot_selection' => $match->pivot->selection ?? null,
            ]);
            return null;
        }

        // Extract team names (with fallback)
        $homeTeam = $match->homeTeam->name ?? $match->home_team ?? 'Unknown';
        $awayTeam = $match->awayTeam->name ?? $match->away_team ?? 'Unknown';

        // Format kickoff time
        $kickoff = $this->formatKickoffTime($match);

        Log::debug('[MLPayloadBuilder] Match transformed successfully', [
            'match_id' => $match->id,
            'markets_count' => count($marketData),
        ]);

        return [
            'match_id' => (int) $match->id,
            'home_team' => (string) $homeTeam,
            'away_team' => (string) $awayTeam,
            'kickoff' => $kickoff,
            'markets' => $marketData,
        ];
    }

    /**
     * Extract and transform market data from the pivot table.
     *
     * The pivot table structure:
     * - pivot->market: The market name/type selected
     * - pivot->selection: The specific outcome selected
     * - pivot->odds: The odds for that selection
     * - pivot->match_data: Additional market data (JSON/array)
     *
     * @param MatchModel $match
     * @return array
     */
    private function extractMarketDataFromPivot(MatchModel $match): array
    {
        $markets = [];

        // Get pivot data
        $pivot = $match->pivot;

        if (!$pivot) {
            Log::debug('[MLPayloadBuilder] No pivot data available', [
                'match_id' => $match->id,
            ]);
            return [];
        }

        // Extract the main market information
        $marketName = $pivot->market ?? null;
        $selection = $pivot->selection ?? null;
        $odds = $pivot->odds ?? 0.0;

        // Get additional market data (stored as array or JSON)
        $additionalData = $this->decodeMarketData($pivot->match_data ?? null);

        // If we have a market and selection, build the market entry
        if (!empty($marketName) && !empty($selection)) {
            $marketCode = $this->generateMarketCode($marketName);

            // Check if match_data contains outcomes array
            $outcomes = [];
            
            if (!empty($additionalData['outcomes']) && is_array($additionalData['outcomes'])) {
                // Use outcomes from match_data
                $outcomes = $this->transformOutcomesFromArray($additionalData['outcomes'], $match->id);
            } else {
                // Create a single outcome from the pivot selection
                $outcomes = [[
                    'outcome_id' => 0,
                    'outcome' => $selection,
                    'label' => $this->generateOutcomeLabel($selection),
                    'odds' => (float) $odds,
                    'sort_order' => 1,
                    'is_default' => true,
                ]];
            }

            if (!empty($outcomes)) {
                $markets[] = [
                    'market_id' => $additionalData['market_id'] ?? 0,
                    'market_name' => (string) $marketName,
                    'market_code' => $marketCode,
                    'market_type' => $additionalData['market_type'] ?? 'standard',
                    'odds' => (float) $odds,
                    'market_data' => $additionalData,
                    'outcomes' => $outcomes,
                ];

                Log::debug('[MLPayloadBuilder] Market extracted from pivot', [
                    'match_id' => $match->id,
                    'market_name' => $marketName,
                    'selection' => $selection,
                    'outcomes_count' => count($outcomes),
                ]);
            }
        } else {
            Log::warning('[MLPayloadBuilder] Incomplete pivot market data', [
                'match_id' => $match->id,
                'has_market' => !empty($marketName),
                'has_selection' => !empty($selection),
                'market' => $marketName,
                'selection' => $selection,
            ]);
        }

        return $markets;
    }

    /**
     * Decode match_data from pivot (handles both array and JSON string).
     *
     * @param mixed $data
     * @return array
     */
    private function decodeMarketData($data): array
    {
        if (is_array($data)) {
            return $data;
        }

        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }

            Log::warning('[MLPayloadBuilder] Invalid match_data JSON', [
                'json_error' => json_last_error_msg(),
                'raw_data' => substr($data, 0, 200),
            ]);
        }

        return [];
    }

    /**
     * Transform outcomes array from match_data into the expected format.
     *
     * @param array $outcomes
     * @param int $matchId
     * @return array
     */
    private function transformOutcomesFromArray(array $outcomes, int $matchId): array
    {
        $result = [];

        foreach ($outcomes as $index => $outcome) {
            // Validate required fields
            if (empty($outcome['outcome'])) {
                Log::debug('[MLPayloadBuilder] Outcome missing required fields, skipping', [
                    'match_id' => $matchId,
                    'outcome_index' => $index,
                    'outcome_data' => $outcome,
                ]);
                continue;
            }

            $result[] = [
                'outcome_id' => (int) ($outcome['outcome_id'] ?? $outcome['id'] ?? 0),
                'outcome' => (string) $outcome['outcome'],
                'label' => (string) ($outcome['label'] ?? $this->generateOutcomeLabel($outcome['outcome'])),
                'odds' => (float) ($outcome['odds'] ?? 0.0),
                'sort_order' => (int) ($outcome['sort_order'] ?? $index + 1),
                'is_default' => (bool) ($outcome['is_default'] ?? ($index === 0)),
            ];
        }

        return $result;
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
     * Generate a human-readable outcome label.
     *
     * @param string $outcomeName
     * @return string
     */
    private function generateOutcomeLabel(string $outcomeName): string
    {
        $labels = [
            'win' => 'Win',
            'lose' => 'Lose',
            'draw' => 'Draw',
            'over' => 'Over',
            'under' => 'Under',
            'yes' => 'Yes',
            'no' => 'No',
            'home' => 'Home Win',
            'away' => 'Away Win',
            'both_teams_score' => 'Both Teams Score',
            '1' => 'Home Win',
            'X' => 'Draw',
            '2' => 'Away Win',
        ];

        return $labels[$outcomeName] ?? ucfirst(str_replace('_', ' ', $outcomeName));
    }

    /**
     * Format kickoff time to ISO-8601 string.
     *
     * @param MatchModel $match
     * @return string|null
     */
    private function formatKickoffTime(MatchModel $match): ?string
    {
        // Try match_date first, then kickoff field
        $dateField = $match->match_date ?? $match->kickoff ?? null;

        if (!$dateField) {
            return null;
        }

        if ($dateField instanceof \DateTimeInterface) {
            return $dateField->format(\DateTime::ATOM);
        }

        if (is_string($dateField)) {
            return $dateField;
        }

        return null;
    }

    /**
     * Count total markets across all matches.
     *
     * @param array $matches
     * @return int
     */
    private function countTotalMarkets(array $matches): int
    {
        return collect($matches)->sum(fn($match) => count($match['markets'] ?? []));
    }
}