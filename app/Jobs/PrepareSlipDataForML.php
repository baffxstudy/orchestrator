<?php

namespace App\Jobs;

use App\Models\MasterSlip;
use App\Models\MatchModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PrepareMLMatchDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Only store the ID for safe serialization.
     */
    protected int $masterSlipId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $masterSlipId)
    {
        $this->masterSlipId = $masterSlipId;
    }

    /**
     * Execute the job.
     *
     * Returns payload array ready for Python engine.
     *
     * Important:
     * - Team forms and head-to-head data have been removed completely.
     * - Eager loads only necessary fields to minimize memory use.
     */
    public function handle(): array
    {
        Log::info('Starting ML match data preparation', [
            'master_slip_id' => $this->masterSlipId,
        ]);

        // Load master slip with minimal necessary relationships/fields
        $masterSlip = $this->loadMasterSlipWithRelationships();

        if (!$masterSlip) {
            Log::error('MasterSlip not found', ['master_slip_id' => $this->masterSlipId]);
            throw new \RuntimeException("MasterSlip {$this->masterSlipId} not found");
        }

        $matchCount = $masterSlip->matches ? $masterSlip->matches->count() : 0;

        Log::info('MasterSlip loaded', [
            'master_slip_id' => $masterSlip->id,
            'match_count' => $matchCount,
        ]);

        // Build payload skeleton
        $payload = [
            'master_slip' => [
                'master_slip_id' => $this->formatMasterSlipId($masterSlip),
                'stake' => (float) ($masterSlip->stake ?? 0),
                'currency' => $masterSlip->currency ?? 'EUR',
                'created_at' => $masterSlip->created_at?->toIso8601String() ?? now()->toIso8601String(),
                'total_matches' => $matchCount,
                'risk_profile' => $masterSlip->risk_profile ?? 'medium',
                'matches' => [],
            ],
        ];

        // Iterate matches (5-8 matches expected) — using eager-loaded relation keeps queries minimal.
        foreach ($masterSlip->matches as $match) {
            try {
                $matchData = $this->prepareMatchData($match, $masterSlip);
                $payload['master_slip']['matches'][] = $matchData;

                Log::debug('Prepared match', [
                    'match_db_id' => $match->id,
                    'match_id' => $matchData['match_id'] ?? null,
                    'home_team' => $matchData['home_team'] ?? 'Unknown',
                    'away_team' => $matchData['away_team'] ?? 'Unknown',
                ]);
            } catch (\Throwable $e) {
                // Log error and continue processing remaining matches
                Log::warning('Failed to prepare single match data; continuing', [
                    'match_db_id' => $match->id ?? null,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
        }

        Log::info('ML match data preparation completed', [
            'master_slip_id' => $masterSlip->id,
            'prepared_matches' => count($payload['master_slip']['matches']),
            'expected_matches' => $matchCount,
        ]);

        return $payload;
    }

    /**
     * Load MasterSlip with the minimal relationships required by the ML engine.
     *
     * Uses select() on relationships to reduce memory footprint.
     */
    protected function loadMasterSlipWithRelationships(): ?MasterSlip
    {
        // Note: field names used here must match your DB schema; adjust if needed.
        return MasterSlip::with([
            'matches' => function ($q) {
                // Select only required match fields
                $q->select([
                    'id',
                    'match_date',
                    'match_time',
                    'venue',
                    'home_team_id',
                    'away_team_id',
                    'league',
                    'competition',
                    'season',
                    'referee',
                ])->with([
                            // Load minimal team info
                            'homeTeam:id,name,city,country',
                            'awayTeam:id,name,city,country',
                            // Load matchMarkets with only the necessary pivot keys and market->outcomes
                            'matchMarkets' => function ($mmQ) {
                            $mmQ->select(['id', 'match_id', 'market_id'])
                                ->with([
                                    'market' => function ($mQ) {
                                        $mQ->select(['id', 'name'])
                                            ->with([
                                                'outcomes' => function ($oQ) {
                                                    $oQ->select(['id', 'market_id', 'name', 'odds', 'type', 'line']);
                                                },
                                            ]);
                                    },
                                ]);
                        },
                        ]);
            },
        ])->find($this->masterSlipId);
    }

    /**
     * Format master slip identifier for ML payload.
     */
    protected function formatMasterSlipId(MasterSlip $masterSlip): string
    {
        if (!empty($masterSlip->custom_id)) {
            return (string) $masterSlip->custom_id;
        }

        return sprintf(
            'MSL-%s-%03d',
            $masterSlip->created_at?->format('Ymd') ?? date('Ymd'),
            $masterSlip->id % 1000
        );
    }

    /**
     * Format a match identifier for ML payload.
     */
    protected function formatMatchId(MatchModel $match): string
    {
        if (!empty($match->custom_id)) {
            return (string) $match->custom_id;
        }

        $league = $match->league ?? 'UNK';
        $leagueCode = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', (string) $league), 0, 3));
        if (empty($leagueCode)) {
            $leagueCode = 'UNK';
        }

        $date = $match->match_date?->format('Ymd') ?? '00000000';

        return sprintf('%s-%s-%03d', $leagueCode, $date, $match->id % 1000);
    }

    /**
     * Prepare data for a single match (core payload).
     *
     * Team forms and head-to-head logic removed per updated ML contract.
     */
    protected function prepareMatchData(MatchModel $match, MasterSlip $masterSlip): array
    {
        // Ensure safe defaults for team and basic values
        $homeTeam = $match->homeTeam ?? null;
        $awayTeam = $match->awayTeam ?? null;

        $homeName = $homeTeam->name ?? 'Unknown';
        $awayName = $awayTeam->name ?? 'Unknown';

        // Basic match info
        $matchData = [
            'match_id' => $this->formatMatchId($match),
            'league' => $match->league ?? 'Unknown League',
            'competition' => $match->competition ?? $match->league ?? 'Unknown Competition',
            'season' => $match->season ?? null,
            'match_date' => $match->match_date?->format('Y-m-d') ?? null,
            'match_time' => $match->match_time?->format('H:i:s') ?? null,
            'venue' => $match->venue ?? 'home',
            'referee' => $match->referee ?? 'Unknown',
            'home_team' => $homeName,
            'away_team' => $awayName,
            'home_team_meta' => [
                'id' => $homeTeam->id ?? ($match->home_team_id ?? null),
                'city' => $homeTeam->city ?? null,
                'country' => $homeTeam->country ?? null,
            ],
            'away_team_meta' => [
                'id' => $awayTeam->id ?? ($match->away_team_id ?? null),
                'city' => $awayTeam->city ?? null,
                'country' => $awayTeam->country ?? null,
            ],
        ];

        // Selected market: use pivot data if present on the eager-loaded relation
        $matchData['selected_market'] = $this->prepareSelectedMarketData($match);

        // Full markets: format markets + outcomes (odds, implied probabilities, etc.)
        $matchData['full_markets'] = $this->prepareFullMarketsData($match);

        // Model inputs: include only ML-required fields (no team forms / h2h)
        $matchData['model_inputs'] = $this->prepareModelInputs($match);

        return $matchData;
    }

    /**
     * Extract selected market data from pivot (preloaded when MasterSlip->matches was eager loaded).
     *
     * Uses $match->pivot when available to avoid per-match queries.
     */
    protected function prepareSelectedMarketData(MatchModel $match): array
    {
        $default = [
            'market_type' => '1X2',
            'selection' => 'Unknown',
            'odds' => 1.0,
            'implied_probability' => 1.0,
            'confidence_rating' => 0.0,
        ];

        // If pivot exists and contains expected keys, use it.
        try {
            $pivot = $match->pivot ?? null;
            if (!$pivot) {
                // No pivot => return defaults
                return $default;
            }

            $odds = (float) ($pivot->odds ?? 1.0);
            $impliedProbability = $odds > 0 ? round(1 / $odds, 3) : 1.0;

            return [
                'market_type' => $pivot->market_type ?? ($pivot->market ?? '1X2'),
                'selection' => $pivot->selection ?? ($pivot->selection_text ?? 'Unknown'),
                'odds' => $odds,
                'implied_probability' => $impliedProbability,
                'confidence_rating' => isset($pivot->confidence_rating) ? (float) $pivot->confidence_rating : 5.0,
            ];
        } catch (\Throwable $e) {
            Log::warning('Failed to extract selected market from pivot; using defaults', [
                'match_db_id' => $match->id ?? null,
                'error' => $e->getMessage(),
            ]);
            return $default;
        }
    }

    /**
     * Prepare full markets data for a match.
     *
     * - Uses eager-loaded matchMarkets -> market -> outcomes.
     * - Produces compact arrays suitable for ML engine.
     */
    protected function prepareFullMarketsData(MatchModel $match): array
    {
        $fullMarkets = [];

        // Ensure relation loaded
        if (!$match->relationLoaded('matchMarkets') || empty($match->matchMarkets)) {
            return $fullMarkets;
        }

        foreach ($match->matchMarkets as $matchMarket) {
            $market = $matchMarket->market ?? null;
            if (!$market) {
                // Skip malformed entries
                continue;
            }

            $options = [];
            $outcomes = $market->outcomes ?? [];

            // outcomes may be empty — include empty options array explicitly
            foreach ($outcomes as $outcome) {
                $odds = (float) ($outcome->odds ?? 1.0);
                $impliedProbability = $odds > 0 ? round(1 / $odds, 3) : 1.0;

                $marketName = strtolower((string) ($market->name ?? ''));

                // Normalize structure by market semantic
                if (str_contains($marketName, 'correct') || str_contains($marketName, 'score')) {
                    $options[] = [
                        'score' => (string) ($outcome->name ?? ''),
                        'odds' => $odds,
                        'implied_probability' => $impliedProbability,
                    ];
                } elseif (str_contains($marketName, 'asian') || str_contains($marketName, 'handicap')) {
                    $options[] = [
                        'handicap' => (string) ($outcome->name ?? ''),
                        'odds' => $odds,
                        'implied_probability' => $impliedProbability,
                    ];
                } elseif (str_contains($marketName, 'over') || str_contains($marketName, 'under')) {
                    $options[] = [
                        'line' => (string) ($outcome->name ?? ''),
                        'odds' => $odds,
                        'implied_probability' => $impliedProbability,
                    ];
                } elseif (str_contains($marketName, 'corner')) {
                    $options[] = [
                        'type' => $outcome->type ?? 'total',
                        'line' => $outcome->line ?? null,
                        'odds' => $odds,
                        'implied_probability' => $impliedProbability,
                    ];
                } else {
                    $options[] = [
                        'selection' => (string) ($outcome->name ?? ''),
                        'odds' => $odds,
                        'implied_probability' => $impliedProbability,
                    ];
                }
            }

            $fullMarkets[] = [
                'market_name' => $market->name ?? 'unknown_market',
                'options' => $options,
            ];
        }

        return $fullMarkets;
    }

    /**
     * Prepare model inputs required by ML engine.
     *
     * Removed any team-forms or h2h inputs. Use match-level and default values only.
     */
    protected function prepareModelInputs(MatchModel $match): array
    {
        // Use properties if present on the match, otherwise use safe defaults
        $home_xg = is_numeric($match->home_xg ?? null) ? (float) $match->home_xg : 0.0;
        $away_xg = is_numeric($match->away_xg ?? null) ? (float) $match->away_xg : 0.0;

        // Venue advantage simplified: home => 0.85, away => 0.15, neutral => 0.5
        $venue = strtolower((string) ($match->venue ?? 'home'));
        $venue_advantage = $venue === 'home' ? 0.85 : ($venue === 'away' ? 0.15 : 0.5);

        // Expected goals: simple composition (can be extended in future)
        $expected_goals = round($home_xg + $away_xg, 2);

        return [
            'home_xg' => round($home_xg, 2),
            'away_xg' => round($away_xg, 2),
            'venue_advantage' => round($venue_advantage, 2),
            'expected_goals' => $expected_goals,
            'weather_impact' => 0.01,
            'referee_bias' => 0.02,
            'volatility_score' => 2.5,
            // Keep numeric defaults for downstream safety
            'confidence_scale' => 1.0,
        ];
    }

    /**
     * Handle job failure - log critical information.
     */
    public function failed(\Throwable $exception): void
    {
        Log::critical('PrepareMLMatchDataJob failed', [
            'master_slip_id' => $this->masterSlipId,
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}