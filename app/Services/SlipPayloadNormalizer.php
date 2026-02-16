<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class SlipPayloadNormalizer
{
    // Valid market codes that Python engine expects
    private const VALID_MARKET_CODES = [
        'MATCH_RESULT',
        'CORRECT_SCORE',
        'ASIAN_HANDICAP',
        'OVER_UNDER',
        'BOTH_TEAMS_TO_SCORE',
        'DOUBLE_CHANCE',
        'HALF_TIME_FULL_TIME',
        'HALF_TIME'
    ];

    /**
     * Normalize payload to ensure it matches Python engine expectations
     */
    public static function normalize(array $payload): array
    {
        // Ensure master_slip exists
        if (!isset($payload['master_slip'])) {
            Log::warning('SlipPayloadNormalizer: Missing master_slip key, creating it');
            $payload['master_slip'] = [];
        }

        // Ensure matches exists inside master_slip
        if (!isset($payload['master_slip']['matches'])) {
            Log::warning('SlipPayloadNormalizer: Missing matches in master_slip');
            
            // Try to recover from root level matches
            if (isset($payload['matches'])) {
                Log::info('SlipPayloadNormalizer: Moving matches from root to master_slip');
                $payload['master_slip']['matches'] = $payload['matches'];
                unset($payload['matches']);
            } else {
                $payload['master_slip']['matches'] = [];
            }
        }

        // Normalize each match
        $payload['master_slip']['matches'] = collect($payload['master_slip']['matches'])
            ->map(function ($match) {
                return self::normalizeMatch($match);
            })
            ->filter(function ($match) {
                // Remove matches with no valid markets
                return !empty($match['match_markets']);
            })
            ->values()
            ->toArray();

        // Log normalization results
        Log::debug('SlipPayloadNormalizer completed', [
            'match_count' => count($payload['master_slip']['matches']),
            'has_master_slip' => true,
            'has_matches_in_master' => true
        ]);

        return $payload;
    }

    /**
     * Normalize a single match
     */
    private static function normalizeMatch(array $match): array
    {
        // Normalize match_id
        if (!isset($match['match_id']) && isset($match['id'])) {
            $match['match_id'] = $match['id'];
        }
        if (!isset($match['id']) && isset($match['match_id'])) {
            $match['id'] = $match['match_id'];
        }

        // Normalize markets → match_markets
        if (!isset($match['match_markets'])) {
            $markets = $match['markets'] ?? [];
            
            if (!empty($markets)) {
                Log::debug('SlipPayloadNormalizer: Converting markets to match_markets', [
                    'match_id' => $match['id'] ?? 'unknown',
                    'markets_count' => count($markets)
                ]);
            }

            $match['match_markets'] = collect($markets)
                ->map(function ($market) {
                    return self::normalizeMarket($market);
                })
                ->filter(function ($market) {
                    // Remove markets with no valid selections
                    return !empty($market['selections']);
                })
                ->values()
                ->toArray();
        } else {
            // Normalize existing match_markets
            $match['match_markets'] = collect($match['match_markets'])
                ->map(function ($market) {
                    return self::normalizeMarket($market);
                })
                ->filter(function ($market) {
                    return !empty($market['selections']);
                })
                ->values()
                ->toArray();
        }

        // Remove temporary fields
        unset($match['markets'], $match['_market_map']);

        return $match;
    }

    /**
     * Normalize a single market
     */
    private static function normalizeMarket(array $market): array
    {
        // Ensure market has market key
        if (!isset($market['market'])) {
            $market['market'] = [
                'code' => $market['code'] ?? $market['market_code'] ?? 'UNKNOWN',
                'name' => $market['name'] ?? $market['market_name'] ?? ''
            ];
        }

        // Normalize market code to UPPERCASE
        if (isset($market['market']['code'])) {
            $originalCode = $market['market']['code'];
            $market['market']['code'] = strtoupper(trim($market['market']['code']));
            
            // Log if code changed
            if ($originalCode !== $market['market']['code']) {
                Log::debug('SlipPayloadNormalizer: Normalized market code', [
                    'original' => $originalCode,
                    'normalized' => $market['market']['code']
                ]);
            }
            
            // Validate against expected codes
            if (!in_array($market['market']['code'], self::VALID_MARKET_CODES)) {
                Log::warning('SlipPayloadNormalizer: Unexpected market code', [
                    'code' => $market['market']['code'],
                    'expected' => self::VALID_MARKET_CODES
                ]);
            }
        }

        // Ensure selections exist and are properly formatted
        if (!isset($market['selections'])) {
            $market['selections'] = [];
        }

        // Normalize each selection
        $market['selections'] = collect($market['selections'])
            ->map(function ($selection) {
                return [
                    'value' => (string) ($selection['value'] ?? $selection['label'] ?? ''),
                    'label' => (string) ($selection['label'] ?? $selection['value'] ?? ''),
                    'odds' => (float) ($selection['odds'] ?? 0)
                ];
            })
            ->filter(function ($selection) {
                // Remove selections with invalid odds
                return $selection['odds'] > 0 && !empty($selection['value']);
            })
            ->values()
            ->toArray();

        return $market;
    }

    /**
     * Validate payload structure (helper method)
     */
    public static function validate(array $payload): array
    {
        $issues = [];

        if (!isset($payload['master_slip'])) {
            $issues[] = 'Missing master_slip key';
        }

        if (!isset($payload['master_slip']['matches'])) {
            $issues[] = 'Missing matches in master_slip';
        }

        if (!empty($issues)) {
            Log::warning('SlipPayloadNormalizer validation issues', [
                'issues' => $issues
            ]);
        }

        return $issues;
    }
}