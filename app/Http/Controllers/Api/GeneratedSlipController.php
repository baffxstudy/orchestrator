<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GeneratedSlip;
use App\Models\HistoricalSlip;
use App\Models\MasterSlip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GeneratedSlipController extends Controller
{
    /**
     * Fetch generated slips for a master slip with normalized response
     */

    public function getGeneratedSlips($masterSlipId)
{
    Log::info('📋 Fetching generated slips', ['master_slip_id' => $masterSlipId]);

    try {
        // Validate and sanitize page input
        $page = max(1, (int) request()->query('page', 1));
        $perPage = 12; // Fixed: 10 slips per page

        // Find the master slip
        $masterSlip = MasterSlip::find($masterSlipId);

        if (!$masterSlip) {
            Log::warning('❌ Master slip not found', ['master_slip_id' => $masterSlipId]);
            return response()->json([
                'success' => false,
                'message' => 'Master slip not found',
            ], 404);
        }

        // Eager load generated slips with legs, ordered
        $query = $masterSlip->generatedSlips()
            ->with(['legs' => function ($q) {
                $q->orderBy('id', 'asc');
            }])
            ->orderBy('created_at', 'desc');

        // Paginate the generated slips directly from DB
        $paginatedSlips = $query->paginate($perPage, ['*'], 'page', $page);

        // Normalize only the current page's slips
        $normalizedSlips = $this->normalizeSlipsCollection($paginatedSlips->items());

        // Use usort for final sorting by confidence + return (same as before)
        usort($normalizedSlips, function ($a, $b) {
            if ($b['confidence_score'] !== $a['confidence_score']) {
                return $b['confidence_score'] <=> $a['confidence_score'];
            }
            return $b['possible_return'] <=> $a['possible_return'];
        });

        // Recalculate summary based on current page only? No — better to keep full summary
        // We'll calculate summary from full count (without loading all slips again)
        $totalSlipsCount = $masterSlip->generatedSlips()->count();

        // For accurate summary stats, we still need aggregates — simple & safe
        $summary = $this->calculateFullSummary($masterSlip);

        return response()->json([
            'success' => true,
            'message' => 'Generated slips retrieved successfully',
            'data' => [
                'master_slip' => [
                    'id' => $masterSlip->id,
                    'custom_id' => $masterSlip->custom_id,
                    'stake' => (float) $masterSlip->stake,
                    'currency' => $masterSlip->currency,
                    'status' => $masterSlip->status,
                    'total_matches' => $masterSlip->total_matches,
                    'risk_profile' => $masterSlip->risk_profile,
                    'totalSlipsCount' => $totalSlipsCount,
                    'created_at' => $masterSlip->created_at->toISOString(),
                    'total_generated_slips' => $masterSlip->total_generated_slips,
                    'failed_slips_count' => $masterSlip->failed_slips_count,
                    'engine_version' => $masterSlip->engine_version,
                ],
                'generated_slips' => $normalizedSlips,
                'summary' => $summary,
            ],
            'pagination' => [
                'current_page' => $paginatedSlips->currentPage(),
                'last_page' => $paginatedSlips->lastPage(),
                'per_page' => $paginatedSlips->perPage(),
                'total' => $paginatedSlips->total(),
                'has_more' => $paginatedSlips->hasMorePages(),
            ],
        ]);

    } catch (\Exception $e) {
        Log::error('💥 Error fetching generated slips', [
            'master_slip_id' => $masterSlipId,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch generated slips',
            'error' => config('app.debug') ? $e->getMessage() : 'Internal server error',
        ], 500);
    }
}

    protected function normalizeSlipsCollection($slips): array
    {
        $generatedSlips = [];

        foreach ($slips as $slip) {
            $legs = [];
            $totalOdds = 1.0;

            foreach ($slip->legs as $leg) {
                $legs[] = [
                    'match_id' => $leg->match_id,
                    'market' => $leg->market,
                    'selection' => $leg->selection,
                    'odds' => (float) $leg->odds,
                    'is_fallback' => (bool) $leg->is_fallback,
                ];
                $totalOdds *= (float) $leg->odds;
            }

            $generatedSlips[] = [
                'id' => $slip->id,
                'slip_id' => $slip->slip_id,
                'stake' => (float) $slip->stake,
                'total_odds' => (float) $slip->total_odds,
                'calculated_odds' => round($totalOdds, 2),
                'possible_return' => (float) $slip->possible_return,
                'risk_level' => $slip->risk_level,
                'confidence_score' => (float) $slip->confidence_score,
                'variation_type' => $slip->variation_type,
                'edge_score' => (float) $slip->edge_score,
                'created_at' => $slip->created_at->toISOString(),
                'legs' => $legs,
                'legs_count' => count($legs),
                'metrics' => [
                    'roi_percentage' => $slip->stake > 0
                        ? round((($slip->possible_return - $slip->stake) / $slip->stake) * 100, 2)
                        : 0,
                    'expected_value' => round($slip->possible_return * ($slip->confidence_score / 100), 2),
                ]
            ];
        }

        return $generatedSlips;
    }

    protected function calculateFullSummary(MasterSlip $masterSlip): array
    {
        $allSlips = $masterSlip->generatedSlips()->get();

        if ($allSlips->isEmpty()) {
            return [
                'total_slips' => 0,
                'total_investment' => 0,
                'total_possible_return' => 0,
                'average_confidence' => 0,
                'risk_distribution' => ['High' => 0, 'Medium' => 0, 'Low' => 0],
                'top_slip' => null,
            ];
        }

        $totalInvestment = $allSlips->sum('stake');
        $totalReturn = $allSlips->sum('possible_return');
        $avgConfidence = $allSlips->avg('confidence_score');

        $riskCounts = $allSlips->groupBy('risk_level')->map->count();
        $riskDistribution = [
            'High' => $riskCounts->get('High', 0),
            'Medium' => $riskCounts->get('Medium', 0),
            'Low' => $riskCounts->get('Low', 0),
        ];

        $topSlip = $allSlips->sortByDesc('confidence_score')->first();

        return [
            'total_slips' => $allSlips->count(),
            'total_investment' => (float) $totalInvestment,
            'total_possible_return' => (float) $totalReturn,
            'average_confidence' => round($avgConfidence, 4),
            'risk_distribution' => $riskDistribution,
            'top_slip' => $topSlip ? $this->normalizeSlipsCollection([$topSlip])[0] : null,
        ];
    }

    protected function normalizeOptSlipsResponse(MasterSlip $masterSlip): array
    {
        $optimizedSlips = [];

        foreach ($masterSlip->optimizedSlips as $slip) {
            $legs = [];
            $totalOdds = 1.0;

            foreach ($slip->legs as $leg) {
                $legs[] = [
                    'match_id' => $leg->match_id,
                    'market' => $leg->market,
                    'selection' => $leg->selection,
                    'odds' => (float) $leg->odds,
                    'is_fallback' => (bool) $leg->is_fallback,
                ];
                $totalOdds *= (float) $leg->odds;
            }

            $optimizedSlips[] = [
                'id' => $slip->id,
                'slip_id' => $slip->slip_id,
                'stake' => (float) $slip->stake,
                'total_odds' => (float) $slip->total_odds,
                'calculated_odds' => round($totalOdds, 2), // For verification
                'possible_return' => (float) $slip->possible_return,
                'risk_level' => $slip->risk_category,
                'confidence_score' => (float) $slip->confidence_score,
                'diversity_score' => $slip->diversity_score,
                'created_at' => $slip->created_at->toISOString(),
                'legs' => $legs,
                'legs_count' => count($legs),
                'metrics' => [
                    'roi_percentage' => $slip->stake > 0 ?
                        round((($slip->possible_return - $slip->stake) / $slip->stake) * 100, 2) : 0,
                    'expected_value' => round($slip->possible_return * ($slip->confidence_score / 100), 2),
                ]
            ];
        }

        // Sort by confidence score (highest first) then by possible return
        usort($optimizedSlips, function ($a, $b) {
            if ($b['confidence_score'] !== $a['confidence_score']) {
                return $b['confidence_score'] <=> $a['confidence_score'];
            }
            return $b['possible_return'] <=> $a['possible_return'];
        });

        return [
            'master_slip' => [
                'id' => $masterSlip->id,
                'custom_id' => $masterSlip->custom_id,
                'stake' => (float) $masterSlip->stake,
                'currency' => $masterSlip->currency,
                'status' => $masterSlip->status,
                'total_matches' => $masterSlip->total_matches,
                'risk_profile' => $masterSlip->risk_profile,
                'created_at' => $masterSlip->created_at->toISOString(),
                'total_generated_slips' => $masterSlip->total_generated_slips,
                'failed_slips_count' => $masterSlip->failed_slips_count,
                'engine_version' => $masterSlip->engine_version,
            ],
            'optimized_slips' => $optimizedSlips,
            'summary' => [
                'total_slips' => count($optimizedSlips),
                'total_investment' => array_sum(array_column($optimizedSlips, 'stake')),
                'total_possible_return' => array_sum(array_column($optimizedSlips, 'possible_return')),
                'average_confidence' => count($optimizedSlips) > 0 ?
                    round(array_sum(array_column($optimizedSlips, 'confidence_score')) / count($optimizedSlips), 2) : 0,
                'risk_distribution' => $this->calculateRiskDistribution($optimizedSlips),
                'top_slip' => !empty($optimizedSlips) ? $optimizedSlips[0] : null,
            ]
        ];
    }


    /**
     * Calculate risk distribution across slips
     */
    protected function calculateRiskDistribution(array $slips): array
    {
        $distribution = [
            'High' => 0,
            'Medium' => 0,
            'Low' => 0,
        ];

        foreach ($slips as $slip) {
            $riskLevel = $slip['risk_level'] ?? 'Medium';
            if (isset($distribution[$riskLevel])) {
                $distribution[$riskLevel]++;
            }
        }

        $total = array_sum($distribution);
        if ($total > 0) {
            foreach ($distribution as $key => $value) {
                $distribution[$key] = [
                    'count' => $value,
                    'percentage' => round(($value / $total) * 100, 1)
                ];
            }
        }

        return $distribution;
    }

    /**
     * Get single generated slip detail
     */
    public function getSlipDetail($generatedSlipId)
    {
        try {
            // Assuming you have a GeneratedSlip model
            $slip = \App\Models\GeneratedSlip::with('legs', 'masterSlip')->find($generatedSlipId);

            if (!$slip) {
                return response()->json([
                    'success' => false,
                    'message' => 'Generated slip not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'slip' => $slip,
                    'master_slip' => $slip->masterSlip,
                    'legs' => $slip->legs,
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching slip detail', [
                'generated_slip_id' => $generatedSlipId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch slip details',
            ], 500);
        }
    }

    public function getOptimizedSlips($masterSlipId)
    {
        Log::info('📋 Fetching optimized slips', ['master_slip_id' => $masterSlipId]);

        try {
            // Find the master slip with its optimized slips and legs
            $masterSlip = MasterSlip::with([
                'optimizedSlips' => function ($query) {
                    $query->orderBy('created_at', 'desc')
                        ->with([
                            'legs' => function ($q) {
                                $q->orderBy('id', 'asc');
                            }
                        ]);
                }
            ])->find($masterSlipId);

            if (!$masterSlip) {
                Log::warning('❌ Master slip not found', ['master_slip_id' => $masterSlipId]);
                return response()->json([
                    'success' => false,
                    'message' => 'Master slip not found',
                    'master_slip_id' => $masterSlipId,
                ], 404);
            }

            Log::info('✅ Master slip found', [
                'master_slip_id' => $masterSlipId,
                'generated_slips_count' => $masterSlip->generatedSlips->count(),
            ]);

            // Normalize the response for frontend
            $normalizedResponse = $this->normalizeOptSlipsResponse($masterSlip);

            return response()->json([
                'success' => true,
                'message' => 'Optimized slips retrieved successfully',
                'data' => $normalizedResponse,
                'count' => count($normalizedResponse['optimized_slips']),
            ]);

        } catch (\Exception $e) {
            Log::error('💥 Error fetching generated slips', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch generated slips',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal server error',
            ], 500);
        }
    }



    /**
     * Resolve generated slips and store in historical_slips table
     * Takes all generated slips, evaluates them against match results,
     * and stores outcomes with complete leg data
     */
    public function resolveGeneratedSlips(): void
    {
        $slips = GeneratedSlip::with(['legs.match', 'masterSlip'])->get();

        Log::info('🔄 Starting slip resolution', ['total_slips' => $slips->count()]);

        foreach ($slips as $slip) {
            try {
                // Skip if no legs or no master slip
                if ($slip->legs->isEmpty() || !$slip->masterSlip) {
                    Log::warning('⚠️ Skipping slip with missing data', [
                        'slip_id' => $slip->slip_id,
                        'has_legs' => !$slip->legs->isEmpty(),
                        'has_master_slip' => !empty($slip->masterSlip),
                    ]);
                    continue;
                }

                $allLegsResolved = true;
                $slipWon = true;
                $totalPayout = 0.0;
                $legsData = [];
                $marketAnalysis = [];

                foreach ($slip->legs as $leg) {
                    $match = $leg->match;

                    // Prepare leg data for storage
                    $legData = [
                        'match_id' => $leg->match_id,
                        'market' => $leg->market,
                        'selection' => $leg->selection,
                        'odds' => (float) $leg->odds,
                        'result' => 'void', // Default
                    ];

                    // Check if match is finished and can be evaluated
                    if (!$match || $match->status !== 'finished') {
                        $allLegsResolved = false;
                        $legData['result'] = 'void';
                        $legData['notes'] = 'Match not finished';
                    } else {
                        // Evaluate the leg
                        $legWon = $this->evaluateLeg(
                            $leg,
                            $match->home_goals,
                            $match->away_goals
                        );

                        $legData['result'] = $legWon ? 'won' : 'lost';
                        $legData['notes'] = $legWon ? 'Leg successful' : 'Leg failed';

                        if (!$legWon) {
                            $slipWon = false;
                        }
                    }

                    $legsData[] = $legData;

                    // Track market performance for analysis
                    $marketKey = $leg->market . '|' . $leg->selection;
                    if (!isset($marketAnalysis[$marketKey])) {
                        $marketAnalysis[$marketKey] = [
                            'market' => $leg->market,
                            'selection' => $leg->selection,
                            'total_legs' => 0,
                            'won_legs' => 0,
                            'lost_legs' => 0,
                            'void_legs' => 0,
                            'average_odds' => 0.0,
                        ];
                    }

                    $marketAnalysis[$marketKey]['total_legs']++;
                    $marketAnalysis[$marketKey][$legData['result'] . '_legs']++;
                    $marketAnalysis[$marketKey]['average_odds'] =
                        ($marketAnalysis[$marketKey]['average_odds'] * ($marketAnalysis[$marketKey]['total_legs'] - 1) + $legData['odds'])
                        / $marketAnalysis[$marketKey]['total_legs'];
                }

                // Determine final slip result
                if (!$allLegsResolved) {
                    $result = 'void';
                    $payout = 0.0;
                } else {
                    $result = $slipWon ? 'won' : 'lost';
                    $payout = $result === 'won'
                        ? $slip->stake * $slip->total_odds
                        : 0.0;
                }

                // Calculate performance score
                $performanceScore = $this->calculatePerformanceScore(
                    $slip->confidence_score,
                    $slip->risk_level,
                    $result,
                    $payout,
                    $slip->stake
                );

                // Prepare market analysis data
                $marketAnalysisData = [];
                foreach ($marketAnalysis as $analysis) {
                    $marketAnalysisData[] = [
                        'market' => $analysis['market'],
                        'selection' => $analysis['selection'],
                        'success_rate' => $analysis['total_legs'] > 0
                            ? ($analysis['won_legs'] / $analysis['total_legs'])
                            : 0.0,
                        'total_occurrences' => $analysis['total_legs'],
                        'average_odds' => round($analysis['average_odds'], 2),
                    ];
                }

                // Create historical slip record
                $historicalSlip = HistoricalSlip::create([
                    'master_slip_id' => $slip->masterSlip->id,
                    'slip_id' => $slip->slip_id,
                    'legs' => $legsData,
                    'total_odds' => (float) $slip->total_odds,
                    'confidence_score' => (float) $slip->confidence_score,
                    'risk_level' => $slip->risk_level,
                    'variation_type' => $slip->variation_type ?? 'core',
                    'stake' => (float) $slip->stake,
                    'result' => $result,
                    'payout' => $result === 'won' ? $payout : 0.0,
                    'market_analysis' => $marketAnalysisData,
                    'performance_score' => $performanceScore,
                    'settled_at' => $allLegsResolved ? now() : null,
                ]);

                // Log the resolution
                Log::info('✅ Slip resolved', [
                    'historical_slip_id' => $historicalSlip->id,
                    'original_slip_id' => $slip->slip_id,
                    'result' => $result,
                    'all_legs_resolved' => $allLegsResolved,
                    'legs_count' => count($legsData),
                    'payout' => $payout,
                    'performance_score' => $performanceScore,
                ]);

            } catch (\Exception $e) {
                Log::error('❌ Failed to resolve slip', [
                    'slip_id' => $slip->slip_id ?? 'unknown',
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                // Create a failed record for tracking
                HistoricalSlip::create([
                    'master_slip_id' => $slip->masterSlip->id ?? null,
                    'slip_id' => $slip->slip_id ?? 'error_' . uniqid(),
                    'legs' => [],
                    'total_odds' => 0.0,
                    'confidence_score' => 0.0,
                    'risk_level' => 'unknown',
                    'variation_type' => 'error',
                    'stake' => 0.0,
                    'result' => 'error',
                    'payout' => 0.0,
                    'market_analysis' => [],
                    'performance_score' => 0.0,
                    'settled_at' => now(),
                ]);
            }
        }

        Log::info('🎯 Slip resolution complete', [
            'total_processed' => $slips->count(),
            'timestamp' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Calculate performance score for a slip
     */
    private function calculatePerformanceScore(
        float $confidenceScore,
        string $riskLevel,
        string $result,
        float $payout,
        float $stake
    ): float {
        $score = 0.0;

        // Base score from result
        if ($result === 'won') {
            $score += 50.0;
            // Bonus for ROI
            if ($stake > 0) {
                $roi = (($payout - $stake) / $stake) * 100;
                $score += min(30.0, $roi);
            }
        } elseif ($result === 'lost') {
            $score += 10.0;
            // Penalty for high confidence loss
            if ($confidenceScore > 0.7) {
                $score -= 20.0;
            }
        } elseif ($result === 'void') {
            $score += 5.0; // Neutral for void
        }

        // Confidence accuracy adjustment
        if ($result === 'won' && $confidenceScore > 0.6) {
            $score += 10.0; // Good prediction
        } elseif ($result === 'lost' && $confidenceScore > 0.6) {
            $score -= 15.0; // Overconfident
        }

        // Risk level adjustment
        if ($result === 'won') {
            $score += match ($riskLevel) {
                'low' => 5.0,
                'medium' => 10.0,
                'high' => 20.0,
                default => 0.0,
            };
        } elseif ($result === 'lost') {
            $score += match ($riskLevel) {
                'low' => 5.0,   // Less penalty for conservative loss
                'medium' => 0.0,
                'high' => -10.0, // More penalty for risky loss
                default => 0.0,
            };
        }

        return max(0.0, $score);
    }

    /**
     * Evaluate if a single leg was successful
     */
    private function evaluateLeg($leg, int $homeGoals, int $awayGoals): bool
    {
        // Handle Asian handicap and other special selections
        if (str_contains($leg->selection, '+') || str_contains($leg->selection, '-')) {
            return $this->evaluateAsianHandicap($leg, $homeGoals, $awayGoals);
        }

        switch ($leg->market) {
            case '1X2':
                return match ($leg->selection) {
                    'home' => $homeGoals > $awayGoals,
                    'draw' => $homeGoals === $awayGoals,
                    'away' => $awayGoals > $homeGoals,
                    default => false
                };

            case 'both_teams_score':
                $bothScored = $homeGoals > 0 && $awayGoals > 0;
                return match ($leg->selection) {
                    'yes', 'Yes' => $bothScored,
                    'no', 'No' => !$bothScored,
                    default => false
                };

            case 'over/under':
                $total = $homeGoals + $awayGoals;
                $selection = strtolower($leg->selection);

                if (str_starts_with($selection, 'over')) {
                    $line = (float) str_replace('over', '', $selection);
                    return $total > $line;
                } elseif (str_starts_with($selection, 'under')) {
                    $line = (float) str_replace('under', '', $selection);
                    return $total < $line;
                }
                return false;

            case 'asian_handicap':
                return $this->evaluateAsianHandicap($leg, $homeGoals, $awayGoals);

            case 'correct_score':
                $expectedScore = strtolower($leg->selection);
                $actualScore = "{$homeGoals}-{$awayGoals}";
                return $expectedScore === $actualScore;

            case 'halftime':
                // Assuming match has halftime scores
                $match = $leg->match;
                $htHome = $match->halftime_home_goals ?? 0;
                $htAway = $match->halftime_away_goals ?? 0;

                return match ($leg->selection) {
                    'home' => $htHome > $htAway,
                    'draw' => $htHome === $htAway,
                    'away' => $htAway > $htHome,
                    default => false
                };

            default:
                Log::warning('⚠️ Unknown market type', [
                    'market' => $leg->market,
                    'selection' => $leg->selection,
                ]);
                return false;
        }
    }

    /**
     * Evaluate Asian handicap bets
     */
    private function evaluateAsianHandicap($leg, int $homeGoals, int $awayGoals): bool
    {
        $selection = $leg->selection;

        // Extract handicap value (e.g., "home -1.5", "away +0.75")
        if (preg_match('/(home|away)\s*([+-]?\d+(?:\.\d+)?)/i', $selection, $matches)) {
            $team = strtolower($matches[1]);
            $handicap = (float) $matches[2];

            $effectiveHomeGoals = $homeGoals;
            $effectiveAwayGoals = $awayGoals;

            if ($team === 'home') {
                $effectiveHomeGoals += $handicap;
            } else {
                $effectiveAwayGoals += $handicap;
            }

            if ($handicap > 0) {
                // Positive handicap: team needs to win after adding handicap
                return $team === 'home'
                    ? $effectiveHomeGoals > $effectiveAwayGoals
                    : $effectiveAwayGoals > $effectiveHomeGoals;
            } else {
                // Negative handicap: team needs to win by more than handicap
                return $team === 'home'
                    ? $effectiveHomeGoals > $effectiveAwayGoals
                    : $effectiveAwayGoals > $effectiveHomeGoals;
            }
        }

        return false;
    }


    /**
     * 
     * 
     * Full compliance with your HistoricalSlip model structure

            Complete leg data storage in JSON format

            Market analysis tracking success rates per market type

            Performance score calculation using your model's method

            Error handling with logging for debugging

            Support for more market types (Asian handicap, correct score, halftime)

            Void handling for unfinished matches

            Proper payout calculation for winning slips

            To use: Call resolveGeneratedSlips() after match results are available. The function will:

            Process all generated slips

            Evaluate each leg against match results

            Store complete historical records

            Calculate performance metrics

            Log everything for auditing
     */

}

// Generated slips routes
// Route::get('/master-slips/{masterSlipId}/generated-slips', [GeneratedSlipController::class, 'getGeneratedSlips'])
//     ->where('masterSlipId', '[0-9]+')
//     ->name('generated-slips.get');

// Route::get('/generated-slips/{generatedSlipId}', [GeneratedSlipController::class, 'getSlipDetail'])
//     ->where('generatedSlipId', '[0-9]+')
//     ->name('generated-slips.detail');