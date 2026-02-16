<?php
namespace App\Services\ML;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class TrainingRowBuilder
{
    /**
     * The closed set Python enforces on strategy.
     * Any value that does not map here collapses to the default.
     */
    private const STRATEGY_MAP = [
        'balanced'           => 'balanced',
        'balanced_portfolio' => 'balanced',
        'maxwin'             => 'maxwin',
        'max_win'            => 'maxwin',
        'maximum_win'        => 'maxwin',
        'compound'           => 'compound',
        'ev_compound'        => 'compound',
        // "standard" / "core" / "default" are not in Python's
        // Literal["balanced","maxwin","compound"].  Collapse to balanced.
        'standard'           => 'balanced',
        'core'               => 'balanced',
        'default'            => 'balanced',
    ];

    /**
     * The closed set Python enforces on risk_level.
     * Normalises any casing / whitespace from the DB to the
     * canonical lowercase string.  Anything unrecognised defaults
     * to "medium" (same conservative choice the old int map made).
     */
    private const RISK_LEVEL_MAP = [
        'low'       => 'low',
        'medium'    => 'medium',
        'med'       => 'medium',
        'high'      => 'high',
        // Extended aliases that may exist in older DB rows
        'very_low'  => 'low',
        'verylow'   => 'low',
        'very_high' => 'high',
        'veryhigh'  => 'high',
    ];

    private const DEFAULT_STRATEGY  = 'balanced';
    private const DEFAULT_RISK      = 'medium';

    /**
     * Build one canonical training row per aggregated slip.
     */
    public function buildRows(Collection $aggregatedSlips): array
    {
        return $aggregatedSlips->map(function ($aggregated) {
            return $this->buildSingleRow($aggregated);
        })->values()->all();
    }

    /**
     * Assemble the exact shape Python's TrainingPayload expects.
     *
     * Every field is explicitly typed and guarded here — this is
     * the last checkpoint before the payload leaves Laravel.
     */
    private function buildSingleRow(array $aggregated): array
    {
        $slip     = $aggregated['slip'];
        $features = $aggregated['aggregated_features'];

        return [
            // ── identity ──────────────────────────────────────────
            // Python: str.  The engine's slip_id field (e.g. "SLIP_0014"),
            // NOT the DB auto-increment primary key.
            'slip_id'        => (string) $slip->slip_id,

            // Python: Literal["balanced", "maxwin", "compound"]
            'strategy'       => $this->normalizeStrategy($slip->strategy),

            // Python: Literal["low", "medium", "high"]
            'risk_level'     => $this->normalizeRiskLevel($slip->risk_level),

            // Python: str (free-form, no constraint)
            'variation_type' => (string) $slip->variation_type,

            // ── core metrics ──────────────────────────────────────
            // Python: float, ge=1.0
            'total_odds'     => $this->clampOdds((float) $slip->total_odds),

            // Python: int, ge=1  (already enforced by query filter)
            'leg_count'      => (int) $features['leg_count'],

            // Python: float, ge=1.0
            'average_leg_odds'              => (float) $features['average_leg_odds'],
            'average_leg_performance_score' => (float) $features['average_leg_performance_score'],

            // Python: float, ge=0.0, le=1.0
            'confidence_score' => $this->clampConfidence((float) $slip->confidence_score),

            // Python: float, gt=0.0
            'stake'            => $this->clampStake((float) $slip->stake),

            // ── market distribution ───────────────────────────────
            // Python: Dict[str, float].  Pads all canonical keys.
            'market_distribution' => $this->ensureMarketDistributionShape(
                $features['market_distribution']
            ),

            // ── labels / outcomes ─────────────────────────────────
            // slip_outcome is already normalised to won|lost|void
            // by SlipAggregationService::normalizeOutcome()
            'slip_outcome'          => (string) $features['slip_outcome'],
            'slip_profit'           => (float) $features['slip_profit'],
            'slip_roi'              => (float) $features['slip_roi'],
            'risk_adjusted_return'  => (float) $features['risk_adjusted_return'],
            'confidence_accuracy'   => (float) $features['confidence_accuracy'],
        ];
    }

    // ──────────────────────────────────────────────────────────────
    // Normalisation helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Collapse any known strategy alias to the three values Python
     * accepts.  Unknown values default to "balanced".
     */
    private function normalizeStrategy(?string $strategy): string
    {
        $key = strtolower(trim($strategy ?? ''));

        if (! isset(self::STRATEGY_MAP[$key])) {
            Log::warning('[ROW BUILDER] Unknown strategy, defaulting', [
                'raw'       => $strategy,
                'defaulted' => self::DEFAULT_STRATEGY,
            ]);
        }

        return self::STRATEGY_MAP[$key] ?? self::DEFAULT_STRATEGY;
    }

    /**
     * Collapse any known risk-level alias to the three values
     * Python accepts.  Unknown values default to "medium".
     */
    private function normalizeRiskLevel(?string $riskLevel): string
    {
        $key = strtolower(trim($riskLevel ?? ''));

        if (! isset(self::RISK_LEVEL_MAP[$key])) {
            Log::warning('[ROW BUILDER] Unknown risk_level, defaulting', [
                'raw'       => $riskLevel,
                'defaulted' => self::DEFAULT_RISK,
            ]);
        }

        return self::RISK_LEVEL_MAP[$key] ?? self::DEFAULT_RISK;
    }

    // ──────────────────────────────────────────────────────────────
    // Pre-send guards  (catch DB garbage before it hits Pydantic)
    // ──────────────────────────────────────────────────────────────

    /** Python: Field(ge=1.0).  Anything below 1.0 is invalid odds. */
    private function clampOdds(float $odds): float
    {
        return max(1.0, $odds);
    }

    /** Python: Field(ge=0.0, le=1.0).  It's a probability. */
    private function clampConfidence(float $confidence): float
    {
        return max(0.0, min(1.0, $confidence));
    }

    /**
     * Python: Field(gt=0.0).  A zero-stake slip is meaningless
     * for training.  Floor to a minimal positive value so the row
     * is not silently rejected — the caller can filter these out
     * upstream if preferred.
     */
    private function clampStake(float $stake): float
    {
        return $stake > 0.0 ? $stake : 0.01;
    }

    // ──────────────────────────────────────────────────────────────
    // Market distribution shape enforcement  (unchanged logic)
    // ──────────────────────────────────────────────────────────────

    /**
     * Pad every canonical market key to 0.0 if absent, then
     * re-normalise so proportions sum to 1.0.
     */
    private function ensureMarketDistributionShape(array $distribution): array
    {
        $canonicalMarkets = [
            'over_under',
            'btts',
            '1x2',
            'correct_score',
            'asian_handicap',
            'draw_no_bet',
            'double_chance',
            'other',
        ];

        $result = [];
        $total  = 0.0;

        foreach ($canonicalMarkets as $market) {
            $proportion      = $distribution[$market] ?? 0.0;
            $result[$market] = $proportion;
            $total          += $proportion;
        }

        if ($total > 0) {
            foreach ($result as $market => $proportion) {
                $result[$market] = (float) round($proportion / $total, 4);
            }
        } else {
            // No data at all — spread evenly rather than sending all zeros
            $even = (float) round(1.0 / count($canonicalMarkets), 4);
            foreach ($canonicalMarkets as $market) {
                $result[$market] = $even;
            }
        }

        return $result;
    }
}