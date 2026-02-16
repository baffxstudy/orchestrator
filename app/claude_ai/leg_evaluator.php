<?php

namespace App\Services\SlipResolution;

use Illuminate\Support\Facades\Log;

class LegEvaluator
{
    // Outcome constants
    const OUTCOME_WON = 'won';
    const OUTCOME_LOST = 'lost';
    const OUTCOME_VOID = 'void';
    const OUTCOME_PENDING = 'pending';

    /**
     * Evaluate a single leg against match results
     */
    public function evaluate($leg, array $matchResults): array
    {
        // Validate leg structure
        if (!isset($leg->market) || !isset($leg->selection)) {
            Log::warning('[LEG VALIDATION] Leg missing required fields', [
                'match_id' => $leg->match_id ?? 'unknown'
            ]);
            return $this->createVoidResult($leg, 'Invalid leg data structure');
        }

        $selection = trim($leg->selection ?? '');
        if (empty($selection)) {
            return $this->createVoidResult($leg, 'Empty selection value');
        }

        $matchId = (string) $leg->match_id;

        if (!isset($matchResults[$matchId])) {
            return $this->createPendingResult($leg, 'No match result provided');
        }

        $matchResult = $matchResults[$matchId];

        // Validate goal data exists
        if (!isset($matchResult['home_goals']) || !isset($matchResult['away_goals'])) {
            Log::warning('[MISSING GOALS] Match result missing goal data', [
                'match_id' => $matchId
            ]);
            return $this->createVoidResult($leg, 'Missing goal data');
        }

        $homeGoals = (int) $matchResult['home_goals'];
        $awayGoals = (int) $matchResult['away_goals'];
        $halftimeHomeGoals = isset($matchResult['halftime_home_goals']) ? (int) $matchResult['halftime_home_goals'] : null;
        $halftimeAwayGoals = isset($matchResult['halftime_away_goals']) ? (int) $matchResult['halftime_away_goals'] : null;

        $normalizedMarket = $this->normalizeMarketType($leg->market);

        try {
            $outcome = match ($normalizedMarket) {
                'MATCH_RESULT' => $this->evaluateMatchResult($selection, $homeGoals, $awayGoals),
                'BTTS' => $this->evaluateBtts($selection, $homeGoals, $awayGoals),
                'OVER_UNDER' => $this->evaluateOverUnder($selection, $homeGoals, $awayGoals),
                'CORRECT_SCORE' => $this->evaluateCorrectScore($selection, $homeGoals, $awayGoals),
                'HALF_TIME' => $this->evaluateHalftime($selection, $halftimeHomeGoals, $halftimeAwayGoals),
                'HT_FT' => $this->evaluateHtFt($selection, $homeGoals, $awayGoals, $halftimeHomeGoals, $halftimeAwayGoals),
                'ASIAN_HANDICAP' => $this->evaluateAsianHandicap($selection, $homeGoals, $awayGoals),
                'DRAW_NO_BET' => $this->evaluateDrawNoBet($selection, $homeGoals, $awayGoals),
                'DOUBLE_CHANCE' => $this->evaluateDoubleChance($selection, $homeGoals, $awayGoals),
                'ODD_EVEN' => $this->evaluateOddEven($selection, $homeGoals, $awayGoals),
                default => self::OUTCOME_VOID
            };
        } catch (\Exception $e) {
            Log::warning('[EVALUATION ERROR] Market evaluation failed', [
                'market' => $normalizedMarket,
                'selection' => $selection,
                'error' => $e->getMessage()
            ]);
            return $this->createVoidResult($leg, 'Evaluation error: ' . $e->getMessage());
        }

        return [
            'match_id' => $leg->match_id,
            'market' => $normalizedMarket,
            'selection' => $leg->selection,
            'odds' => (float) $leg->odds,
            'outcome' => $outcome,
            'actual_score' => "{$homeGoals}-{$awayGoals}",
            'notes' => $this->generateOutcomeNotes($normalizedMarket, $leg->selection, $outcome, $homeGoals, $awayGoals)
        ];
    }

    private function normalizeMarketType(string $market): string
    {
        $market = strtolower(trim($market));
        $market = str_replace(['_market', ' market'], '', $market);

        $normalizationMap = [
            '1x2' => 'MATCH_RESULT',
            'match_result' => 'MATCH_RESULT',
            'full_time_result' => 'MATCH_RESULT',
            'fulltime result' => 'MATCH_RESULT',
            'full time result' => 'MATCH_RESULT',
            'winner' => 'MATCH_RESULT',
            'match winner' => 'MATCH_RESULT',
            
            'over/under' => 'OVER_UNDER',
            'over_under' => 'OVER_UNDER',
            'total_goals' => 'OVER_UNDER',
            'total goals' => 'OVER_UNDER',
            'goals over/under' => 'OVER_UNDER',
            'ou' => 'OVER_UNDER',
            
            'btts' => 'BTTS',
            'both_teams_score' => 'BTTS',
            'both teams score' => 'BTTS',
            'both teams to score' => 'BTTS',
            'gg' => 'BTTS',
            
            'correct_score' => 'CORRECT_SCORE',
            'correct score' => 'CORRECT_SCORE',
            'score' => 'CORRECT_SCORE',
            'exact score' => 'CORRECT_SCORE',
            
            'asian_handicap' => 'ASIAN_HANDICAP',
            'asian handicap' => 'ASIAN_HANDICAP',
            'handicap' => 'ASIAN_HANDICAP',
            'ahc' => 'ASIAN_HANDICAP',
            
            'draw_no_bet' => 'DRAW_NO_BET',
            'draw no bet' => 'DRAW_NO_BET',
            'dnb' => 'DRAW_NO_BET',
            
            'halftime' => 'HALF_TIME',
            'half_time' => 'HALF_TIME',
            'half time' => 'HALF_TIME',
            'ht' => 'HALF_TIME',
            'halftime_result' => 'HALF_TIME',
            'half time result' => 'HALF_TIME',
            
            'halftime/fulltime' => 'HT_FT',
            'ht/ft' => 'HT_FT',
            'half_time_full_time' => 'HT_FT',
            'double_result' => 'HT_FT',
            'ht_ft' => 'HT_FT',
            
            'double_chance' => 'DOUBLE_CHANCE',
            'double chance' => 'DOUBLE_CHANCE',
            'dc' => 'DOUBLE_CHANCE',
            
            'odd/even' => 'ODD_EVEN',
            'odd_even' => 'ODD_EVEN',
            'odd or even' => 'ODD_EVEN',
        ];

        return $normalizationMap[$market] ?? strtoupper($market);
    }

    private function normalizeTeamSelection(string $selection): ?string
    {
        $selection = strtolower(trim($selection));
        
        $map = [
            'home' => '1', '1' => '1', 'h' => '1', 'home win' => '1',
            'draw' => 'x', 'x' => 'x', 'd' => 'x',
            'away' => '2', '2' => '2', 'a' => '2', 'away win' => '2'
        ];
        
        if (isset($map[$selection])) {
            return $map[$selection];
        }
        
        $parts = preg_split('/[\s\-\_\/]+/', $selection);
        foreach ($parts as $part) {
            if (isset($map[$part])) {
                return $map[$part];
            }
        }
        
        return null;
    }

    private function evaluateMatchResult(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = $this->normalizeTeamSelection($selection);
        
        if ($normalized === null) {
            return self::OUTCOME_VOID;
        }

        if ($homeGoals > $awayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($awayGoals > $homeGoals) {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === 'x') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    private function evaluateBtts(string $selection, int $homeGoals, int $awayGoals): string
    {
        $selection = strtolower(trim($selection));
        $bothScored = ($homeGoals > 0 && $awayGoals > 0);

        if ($selection === 'yes' || $selection === 'gg' || $selection === 'btts yes') {
            return $bothScored ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($selection === 'no' || $selection === 'ng' || $selection === 'btts no') {
            return !$bothScored ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }

        return self::OUTCOME_VOID;
    }

    private function evaluateOverUnder(string $selection, int $homeGoals, int $awayGoals): string
    {
        $totalGoals = $homeGoals + $awayGoals;

        if (!preg_match('/(over|under|o|u)\s*([\d\.]+)|([\d\.]+)\s*(over|under|o|u)/i', $selection, $matches)) {
            return self::OUTCOME_VOID;
        }

        $direction = strtolower($matches[1] ?? $matches[4] ?? '');
        $line = (float) ($matches[2] ?? $matches[3] ?? 0);

        if ($direction === 'o' || $direction === 'over') {
            $direction = 'over';
        } elseif ($direction === 'u' || $direction === 'under') {
            $direction = 'under';
        }

        $isWholeNumber = (abs($line - round($line)) < 0.001);

        if ($direction === 'over') {
            if ($totalGoals > $line) {
                return self::OUTCOME_WON;
            } elseif ($isWholeNumber && $totalGoals == $line) {
                return self::OUTCOME_VOID;
            } else {
                return self::OUTCOME_LOST;
            }
        } elseif ($direction === 'under') {
            if ($totalGoals < $line) {
                return self::OUTCOME_WON;
            } elseif ($isWholeNumber && $totalGoals == $line) {
                return self::OUTCOME_VOID;
            } else {
                return self::OUTCOME_LOST;
            }
        }

        return self::OUTCOME_VOID;
    }

    private function evaluateCorrectScore(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = strtolower(str_replace([' ', ':'], '-', trim($selection)));
        $actualScore = "{$homeGoals}-{$awayGoals}";

        return ($normalized === $actualScore) ? self::OUTCOME_WON : self::OUTCOME_LOST;
    }

    private function evaluateHalftime(?string $selection, ?int $halftimeHomeGoals, ?int $halftimeAwayGoals): string
    {
        if ($halftimeHomeGoals === null || $halftimeAwayGoals === null) {
            return self::OUTCOME_VOID;
        }

        if ($halftimeHomeGoals < 0 || $halftimeAwayGoals < 0) {
            return self::OUTCOME_VOID;
        }

        $normalized = $this->normalizeTeamSelection($selection ?? '');
        
        if ($normalized === null) {
            return self::OUTCOME_VOID;
        }

        if ($halftimeHomeGoals > $halftimeAwayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($halftimeAwayGoals > $halftimeHomeGoals) {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === 'x') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    private function evaluateHtFt(
        string $selection,
        int $homeGoals,
        int $awayGoals,
        ?int $halftimeHomeGoals,
        ?int $halftimeAwayGoals
    ): string {
        if ($halftimeHomeGoals === null || $halftimeAwayGoals === null) {
            return self::OUTCOME_VOID;
        }

        $parts = preg_split('/[\/|\\\\]+/', strtolower(trim($selection)));
        if ($parts === false || count($parts) !== 2) {
            $parts = preg_split('/[\-:\s]+/', strtolower(trim($selection)), 2);
            if ($parts === false || count($parts) !== 2) {
                return self::OUTCOME_VOID;
            }
        }

        list($htSelectionRaw, $ftSelectionRaw) = $parts;
        $htSelectionRaw = trim($htSelectionRaw);
        $ftSelectionRaw = trim($ftSelectionRaw);

        $htOutcome = $this->evaluateHalftime($htSelectionRaw, $halftimeHomeGoals, $halftimeAwayGoals);
        if ($htOutcome === self::OUTCOME_VOID) {
            return self::OUTCOME_VOID;
        }

        $ftOutcome = $this->evaluateMatchResult($ftSelectionRaw, $homeGoals, $awayGoals);

        if ($htOutcome === self::OUTCOME_WON && $ftOutcome === self::OUTCOME_WON) {
            return self::OUTCOME_WON;
        } else {
            return self::OUTCOME_LOST;
        }
    }

    private function evaluateAsianHandicap(string $selection, int $homeGoals, int $awayGoals): string
    {
        $s = strtolower(trim($selection));
        $team = null;
        $handicap = null;

        if (preg_match('/\b(home|away)\b.*?([+-]?\d+(\.\d+)?)/i', $s, $m)) {
            $team = strtolower(trim($m[1]));
            $handicap = (float) str_replace(' ', '', $m[2]);
        } elseif (preg_match('/([+-]?\d+(\.\d+)?)\s*(home|away)?/i', $s, $m2)) {
            $handicap = (float) str_replace(' ', '', $m2[1]);
            if (!empty($m2[3])) {
                $team = strtolower(trim($m2[3]));
            }
        }

        if ($team === null) {
            $team = 'home';
        }

        if ($handicap === null) {
            return self::OUTCOME_VOID;
        }

        $absFraction = abs($handicap) - floor(abs($handicap));
        $fractionRounded = round($absFraction, 3);

        $evalSingle = function (string $team, float $handicap, int $homeGoals, int $awayGoals) use ($fractionRounded) {
            if ($team === 'home') {
                $adjustedHome = $homeGoals + $handicap;
                $adjustedAway = $awayGoals;
            } else {
                $adjustedHome = $homeGoals;
                $adjustedAway = $awayGoals + $handicap;
            }

            $diff = $adjustedHome - $adjustedAway;

            if ($fractionRounded > 0.01 && $fractionRounded < 0.99) {
                if ($diff > 0) {
                    return self::OUTCOME_WON;
                } elseif ($diff < 0) {
                    return self::OUTCOME_LOST;
                } else {
                    return self::OUTCOME_VOID;
                }
            }

            if ($diff > 0) {
                return self::OUTCOME_WON;
            } elseif ($diff < 0) {
                return self::OUTCOME_LOST;
            } else {
                return self::OUTCOME_VOID;
            }
        };

        if (abs($fractionRounded - 0.25) < 0.01 || abs($fractionRounded - 0.75) < 0.01) {
            $lower = floor($handicap * 2) / 2;
            $upper = ceil($handicap * 2) / 2;

            $outcomeLower = $evalSingle($team, $lower, $homeGoals, $awayGoals);
            $outcomeUpper = $evalSingle($team, $upper, $homeGoals, $awayGoals);

            if ($outcomeLower === self::OUTCOME_WON && $outcomeUpper === self::OUTCOME_WON) {
                return self::OUTCOME_WON;
            } elseif ($outcomeLower === self::OUTCOME_LOST && $outcomeUpper === self::OUTCOME_LOST) {
                return self::OUTCOME_LOST;
            } else {
                return self::OUTCOME_VOID;
            }
        }

        return $evalSingle($team, $handicap, $homeGoals, $awayGoals);
    }

    private function evaluateDrawNoBet(string $selection, int $homeGoals, int $awayGoals): string
    {
        $normalized = $this->normalizeTeamSelection($selection);
        
        if ($normalized === null || $normalized === 'x') {
            return self::OUTCOME_VOID;
        }

        if ($homeGoals === $awayGoals) {
            return self::OUTCOME_VOID;
        }

        if ($homeGoals > $awayGoals) {
            return ($normalized === '1') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } else {
            return ($normalized === '2') ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
    }

    private function evaluateDoubleChance(string $selection, int $homeGoals, int $awayGoals): string
    {
        $selection = strtolower(trim($selection));
        $selection = str_replace([' ', '-', '_'], '', $selection);

        $actualResult = '';
        if ($homeGoals > $awayGoals) {
            $actualResult = '1';
        } elseif ($awayGoals > $homeGoals) {
            $actualResult = '2';
        } else {
            $actualResult = 'x';
        }

        $doubleChanceMap = [
            '1x' => ['1', 'x'],
            'x1' => ['1', 'x'],
            '12' => ['1', '2'],
            '21' => ['1', '2'],
            'x2' => ['x', '2'],
            '2x' => ['x', '2'],
            'homedraw' => ['1', 'x'],
            'homeoraway' => ['1', '2'],
            'awaydraw' => ['x', '2'],
        ];

        if (!isset($doubleChanceMap[$selection])) {
            return self::OUTCOME_VOID;
        }

        $winningResults = $doubleChanceMap[$selection];

        return in_array($actualResult, $winningResults) ? self::OUTCOME_WON : self::OUTCOME_LOST;
    }

    private function evaluateOddEven(string $selection, int $homeGoals, int $awayGoals): string
    {
        $totalGoals = $homeGoals + $awayGoals;
        $isEven = ($totalGoals % 2 === 0);

        $selection = strtolower(trim($selection));

        if ($selection === 'odd') {
            return !$isEven ? self::OUTCOME_WON : self::OUTCOME_LOST;
        } elseif ($selection === 'even') {
            return $isEven ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }

        return self::OUTCOME_VOID;
    }

    private function generateOutcomeNotes(
        string $market,
        string $selection,
        string $outcome,
        int $homeGoals,
        int $awayGoals
    ): string {
        $actualScore = "{$homeGoals}-{$awayGoals}";

        return match($outcome) {
            self::OUTCOME_WON => "✓ {$market}: {$selection} was correct ({$actualScore})",
            self::OUTCOME_LOST => "✗ {$market}: {$selection} was incorrect ({$actualScore})",
            self::OUTCOME_VOID => "⊘ {$market}: {$selection} was voided ({$actualScore})",
            self::OUTCOME_PENDING => "⏳ {$market}: {$selection} is pending",
            default => "? Unknown outcome"
        };
    }

    private function createVoidResult($leg, string $notes): array
    {
        return [
            'match_id' => $leg->match_id,
            'market' => $leg->market,
            'selection' => $leg->selection,
            'odds' => (float) $leg->odds,
            'outcome' => self::OUTCOME_VOID,
            'notes' => $notes
        ];
    }

    private function createPendingResult($leg, string $notes): array
    {
        return [
            'match_id' => $leg->match_id,
            'market' => $leg->market,
            'selection' => $leg->selection,
            'odds' => (float) $leg->odds,
            'outcome' => self::OUTCOME_PENDING,
            'notes' => $notes
        ];
    }
}
