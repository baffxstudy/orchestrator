<?php

namespace App\Services\SlipResolution;

class PerformanceCalculator
{
    /**
     * Calculate slip-level performance score (0-100 scale)
     */
    public function calculateSlipPerformance(
        float $confidence,
        string $riskLevel,
        string $result,
        float $payout,
        float $stake
    ): float {
        if ($result === 'error') {
            return 0.0;
        }

        if ($result === 'void') {
            return 50.0; // Neutral score for voided slips
        }

        if ($result === 'lost') {
            return max(0.0, 25.0 * (1 - $confidence)); // Partial credit for low confidence losses
        }

        // Win scenario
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

    /**
     * Calculate leg-level performance score (0-100 scale)
     */
    public function calculateLegPerformance(
        bool $wasCorrectPick,
        float $odds,
        float $impliedProbability,
        float $confidence
    ): float {
        if (!$wasCorrectPick) {
            return 0.0;
        }

        // Base score for winning
        $baseScore = 50.0;

        // Bonus for higher odds (riskier picks that paid off)
        $oddsBonus = min(25.0, ($odds - 1.0) * 5.0);

        // Bonus for confidence alignment (high confidence + win)
        $confidenceBonus = $confidence * 25.0;

        $totalScore = $baseScore + $oddsBonus + $confidenceBonus;

        return min(100.0, $totalScore);
    }

    /**
     * Calculate value score (how good was the bet in hindsight)
     */
    public function calculateValueScore(
        bool $wasCorrectPick,
        float $impliedProbability,
        float $confidence
    ): float {
        // If lost, value score is negative
        if (!$wasCorrectPick) {
            return -abs($confidence - $impliedProbability) * 100;
        }

        // If won, positive value score based on edge
        $edge = $confidence - $impliedProbability;
        return max(0.0, $edge * 100);
    }
}
