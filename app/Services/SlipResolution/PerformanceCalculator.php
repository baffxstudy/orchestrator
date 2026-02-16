<?php

namespace App\Services\SlipResolution;

class PerformanceCalculator
{
    /**
     * Build a leg performance row array (not persisted).
     * The array keys should map to the LegPerformance model fillable columns.
     */
    public function buildLegPerformanceRow(
        $generatedSlip,
        $leg,
        array $evaluation,
        int $legIndex,
        array $matchResults,
        $resolvedAt
    ): array {
        $odds = (float) ($leg->odds ?? 0.0);
        $impliedProbability = $odds > 0 ? 1 / $odds : 0.0;
        $wasCorrect = ($evaluation['outcome'] === 'won');
        $preMatchConfidence = $leg->confidence ?? 0.5;

        // simple performance score — you can replace with more advanced logic
        $performanceScore = $this->calculateLegPerformanceScore($wasCorrect, $odds, $impliedProbability, $preMatchConfidence);
        $valueScore = $this->calculateValueScore($wasCorrect, $impliedProbability, $preMatchConfidence);

        // find match result data
        $matchId = (string) $leg->match_id;
        $matchResult = $matchResults[$matchId] ?? [];

        $homeGoals = isset($matchResult['home_goals']) ? (int)$matchResult['home_goals'] : null;
        $awayGoals = isset($matchResult['away_goals']) ? (int)$matchResult['away_goals'] : null;
        $halftimeHome = isset($matchResult['halftime_home_goals']) ? (int)$matchResult['halftime_home_goals'] : null;
        $halftimeAway = isset($matchResult['halftime_away_goals']) ? (int)$matchResult['halftime_away_goals'] : null;

        return [
            'match_id' => $leg->match_id,
            'leg_identifier' => $leg->id,
            'leg_position' => $legIndex + 1,
            'market' => $leg->market,
            'selection' => $leg->selection,
            'odds' => $odds,
            'implied_probability' => $impliedProbability,
            'result' => $evaluation['outcome'],
            'payout_multiplier' => $evaluation['outcome'] === 'won' ? $odds : ($evaluation['outcome'] === 'void' ? 1.0 : 0.0),

            'home_goals' => $homeGoals,
            'away_goals' => $awayGoals,
            'halftime_home_goals' => $halftimeHome,
            'halftime_away_goals' => $halftimeAway,

            'match_metadata' => [
                'home_team' => $leg->home_team ?? null,
                'away_team' => $leg->away_team ?? null,
                'match_date' => $leg->match_date ?? null,
                'league' => $leg->league ?? null,
            ],

            'performance_score' => $performanceScore,
            'value_score' => $valueScore,
            'was_correct_pick' => $wasCorrect,
            'performance_notes' => $evaluation['notes'] ?? null,

            'pre_match_confidence' => $preMatchConfidence,
            'actual_probability' => $wasCorrect ? 1.0 : 0.0,

            'settled_at' => $resolvedAt,
            'evaluated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function calculateLegPerformanceScore(bool $wasCorrect, float $odds, float $impliedProbability, float $confidence): float
    {
        if (!$wasCorrect) {
            return 0.0;
        }

        $baseScore = 50.0;
        $oddsBonus = min(25.0, ($odds - 1.0) * 5.0);
        $confidenceBonus = $confidence * 25.0;
        $total = $baseScore + $oddsBonus + $confidenceBonus;

        return min(100.0, $total);
    }

    public function calculateValueScore(bool $wasCorrect, float $impliedProbability, float $confidence): float
    {
        if (!$wasCorrect) {
            return -abs($confidence - $impliedProbability) * 100;
        }

        $edge = $confidence - $impliedProbability;
        return max(0.0, $edge * 100);
    }

    public function calculateSlipScore(float $confidence, string $riskLevel, string $result, float $payout, float $stake): float
    {
        if ($result === 'error') {
            return 0.0;
        }

        if ($result === 'void') {
            return 50.0;
        }

        if ($result === 'lost') {
            return max(0.0, 25.0 * (1 - $confidence));
        }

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
}