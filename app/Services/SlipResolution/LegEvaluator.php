<?php

declare (strict_types = 1);

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlipLeg;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deterministic leg evaluation engine - FIXED VERSION
 */
final class LegEvaluator
{
    // Market type constants
    private const MARKET_MATCH_RESULT   = 'MATCH_RESULT';
    private const MARKET_BTTS           = 'BTTS';
    private const MARKET_OVER_UNDER     = 'OVER_UNDER';
    private const MARKET_CORRECT_SCORE  = 'CORRECT_SCORE';
    private const MARKET_HALF_TIME      = 'HALF_TIME';
    private const MARKET_HT_FT          = 'HT_FT';
    private const MARKET_ASIAN_HANDICAP = 'ASIAN_HANDICAP';
    private const MARKET_DRAW_NO_BET    = 'DRAW_NO_BET';
    private const MARKET_DOUBLE_CHANCE  = 'DOUBLE_CHANCE';
    private const MARKET_ODD_EVEN       = 'ODD_EVEN';

    /**
     * FIXED: Comprehensive market normalization map
     */
    private const MARKET_MAP = [
        // Match Result
        '1x2'                  => self::MARKET_MATCH_RESULT,
        'matchresult'          => self::MARKET_MATCH_RESULT,
        'match_result'         => self::MARKET_MATCH_RESULT,
        'matchwinner'          => self::MARKET_MATCH_RESULT,
        'match_winner'         => self::MARKET_MATCH_RESULT,
        'fulltimeresult'       => self::MARKET_MATCH_RESULT,
        'full_time_result'     => self::MARKET_MATCH_RESULT,
        'ftresult'             => self::MARKET_MATCH_RESULT,
        'ft_result'            => self::MARKET_MATCH_RESULT,
        '3way'                 => self::MARKET_MATCH_RESULT,

        // BTTS - FIXED
        'btts'                 => self::MARKET_BTTS,
        'bothteamstoscore'     => self::MARKET_BTTS,
        'both_teams_to_score'  => self::MARKET_BTTS,
        'bothteamsscore'       => self::MARKET_BTTS, // ADDED THIS
        'gg'                   => self::MARKET_BTTS,
        'goalsgoals'           => self::MARKET_BTTS,
        'goals_goals'          => self::MARKET_BTTS,

        // Over/Under
        'overunder'            => self::MARKET_OVER_UNDER,
        'over_under'           => self::MARKET_OVER_UNDER,
        'over/under'           => self::MARKET_OVER_UNDER,
        'ou'                   => self::MARKET_OVER_UNDER,
        'totalgoals'           => self::MARKET_OVER_UNDER,
        'total_goals'          => self::MARKET_OVER_UNDER,

        // Correct Score
        'correctscore'         => self::MARKET_CORRECT_SCORE,
        'correct_score'        => self::MARKET_CORRECT_SCORE,
        'exactscore'           => self::MARKET_CORRECT_SCORE,
        'exact_score'          => self::MARKET_CORRECT_SCORE,
        'score'                => self::MARKET_CORRECT_SCORE,

        // Half-Time - FIXED
        'halftime'             => self::MARKET_HALF_TIME,
        'half_time'            => self::MARKET_HALF_TIME,
        'halftimeresult'       => self::MARKET_HALF_TIME, // ADDED THIS
        'half_time_result'     => self::MARKET_HALF_TIME,
        'ht'                   => self::MARKET_HALF_TIME,
        'htresult'             => self::MARKET_HALF_TIME,
        'ht_result'            => self::MARKET_HALF_TIME,

        // HT/FT
        'htft'                 => self::MARKET_HT_FT,
        'ht_ft'                => self::MARKET_HT_FT,
        'ht/ft'                => self::MARKET_HT_FT,
        'halftimefulltime'     => self::MARKET_HT_FT,
        'halftime_fulltime'    => self::MARKET_HT_FT,
        'half_time_full_time'  => self::MARKET_HT_FT,

        // Asian Handicap
        'asianhandicap'        => self::MARKET_ASIAN_HANDICAP,
        'asian_handicap'       => self::MARKET_ASIAN_HANDICAP,
        'handicap'             => self::MARKET_ASIAN_HANDICAP,
        'ah'                   => self::MARKET_ASIAN_HANDICAP,

        // Draw No Bet
        'drawnobet'            => self::MARKET_DRAW_NO_BET,
        'draw_no_bet'          => self::MARKET_DRAW_NO_BET,
        'dnb'                  => self::MARKET_DRAW_NO_BET,

        // Double Chance
        'doublechance'         => self::MARKET_DOUBLE_CHANCE,
        'double_chance'        => self::MARKET_DOUBLE_CHANCE,
        'dc'                   => self::MARKET_DOUBLE_CHANCE,

        // Odd/Even
        'oddeven'              => self::MARKET_ODD_EVEN,
        'odd_even'             => self::MARKET_ODD_EVEN,
        'odd/even'             => self::MARKET_ODD_EVEN,
        'totalgoalsoddeven'    => self::MARKET_ODD_EVEN,
        'total_goals_odd_even' => self::MARKET_ODD_EVEN,
    ];

    public function evaluate(GeneratedSlipLeg $leg, array $matchResults): array
    {
        // Step 1: Validate
        if (! isset($leg->market, $leg->selection, $leg->match_id)) {
            Log::warning('[LEG EVALUATOR] Missing required fields', [
                'leg_id' => $leg->id,
            ]);
            return $this->buildResult($leg, Outcome::ERROR, null, 'Invalid leg: missing fields');
        }

        // Step 2: Get match
        $matchId = (string) $leg->match_id;
        if (! isset($matchResults[$matchId])) {
            return $this->buildResult($leg, Outcome::PENDING, null, 'Match result pending');
        }

        $match = $matchResults[$matchId];
        if (! isset($match['home_goals'], $match['away_goals'])) {
            return $this->buildResult($leg, Outcome::VOID, null, 'Invalid match data');
        }

        // Step 3: Normalize market
        $market = $this->normalizeMarket($leg->market);

        // Step 4: Dispatch
        try {
            $result = $this->dispatch($market, $leg->selection, $match);
            return $this->buildResult($leg, $result['outcome'], $result['actual'], $result['notes']);
        } catch (Throwable $e) {
            Log::error('[LEG EVALUATOR] Evaluation failed', [
                'leg_id' => $leg->id,
                'market' => $market,
                'error'  => $e->getMessage(),
            ]);
            return $this->buildResult(
                $leg,
                Outcome::ERROR,
                sprintf('%d-%d', $match['home_goals'], $match['away_goals']),
                'Evaluation error: ' . $e->getMessage()
            );
        }
    }

    private function dispatch(string $market, string $selection, array $match): array
    {
        return match ($market) {
            self::MARKET_MATCH_RESULT   => $this->evalMatchResult($selection, $match),
            self::MARKET_BTTS           => $this->evalBtts($selection, $match),
            self::MARKET_OVER_UNDER     => $this->evalOverUnder($selection, $match),
            self::MARKET_CORRECT_SCORE  => $this->evalCorrectScore($selection, $match),
            self::MARKET_HALF_TIME      => $this->evalHalfTime($selection, $match),
            self::MARKET_HT_FT          => $this->evalHtFt($selection, $match),
            self::MARKET_ASIAN_HANDICAP => $this->evalAsianHandicap($selection, $match),
            self::MARKET_DRAW_NO_BET    => $this->evalDrawNoBet($selection, $match),
            self::MARKET_DOUBLE_CHANCE  => $this->evalDoubleChance($selection, $match),
            self::MARKET_ODD_EVEN       => $this->evalOddEven($selection, $match),
            default                     => $this->evalUnsupported($market, $selection, $match),
        };
    }

    // Market evaluators (same as before)
    private function evalMatchResult(string $selection, array $match): array
    {
        $h     = (int) $match['home_goals'];
        $a     = (int) $match['away_goals'];
        $score = "{$h}-{$a}";
        $sel   = $this->normTeam($selection);
        if ($sel === null) {
            return ['outcome' => Outcome::VOID, 'actual' => $score, 'notes' => "Invalid: {$selection}"];
        }
        $result = $h > $a ? '1' : ($h < $a ? '2' : 'x');
        $won    = $sel === $result;
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $score,
            'notes'   => sprintf('%s %s (%s)', $won ? 'Won' : 'Lost', $this->descTeam($sel), $score),
        ];
    }

    private function evalBtts(string $selection, array $match): array
    {
        $h     = (int) $match['home_goals'];
        $a     = (int) $match['away_goals'];
        $score = "{$h}-{$a}";
        $both  = ($h > 0 && $a > 0);
        $pred  = match (strtolower(trim($selection))) {
            'yes', 'y', '1', 'true', 'gg' => true,
            'no', 'n', '0', 'false', 'ng' => false,
            default => null,
        };
        if ($pred === null) {
            return ['outcome' => Outcome::VOID, 'actual' => $score, 'notes' => "Invalid BTTS: {$selection}"];
        }
        $won = $pred === $both;
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $score,
            'notes'   => sprintf('BTTS %s: pred=%s, actual=%s', $won ? 'won' : 'lost', $pred ? 'Yes' : 'No', $both ? 'Yes' : 'No'),
        ];
    }

    private function evalOverUnder(string $selection, array $match): array
    {
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $total  = $h + $a;
        $actual = "{$total} goals ({$h}-{$a})";
        if (! preg_match('/^(over|under|o|u)\s*(\d+\.?\d*)$/i', trim($selection), $m)) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid O/U: {$selection}"];
        }
        $isOver = in_array(strtolower($m[1]), ['over', 'o'], true);
        $line   = (float) $m[2];
        $won    = $isOver ? ($total > $line) : ($total < $line);
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $actual,
            'notes'   => sprintf('%s %.1f: %d goals', $isOver ? 'Over' : 'Under', $line, $total),
        ];
    }

    private function evalCorrectScore(string $selection, array $match): array
    {
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $actual = "{$h}-{$a}";
        if (! preg_match('/^(\d+)[-:](\d+)$/', trim($selection), $m)) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid score: {$selection}"];
        }
        $ph  = (int) $m[1];
        $pa  = (int) $m[2];
        $won = ($ph === $h && $pa === $a);
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $actual,
            'notes'   => sprintf('Predicted %d-%d, actual %s', $ph, $pa, $actual),
        ];
    }

    private function evalHalfTime(string $selection, array $match): array
    {
        $hth = $match['halftime_home_goals'] ?? null;
        $hta = $match['halftime_away_goals'] ?? null;
        if ($hth === null || $hta === null) {
            return ['outcome' => Outcome::VOID, 'actual' => 'HT N/A', 'notes' => 'HT data missing'];
        }
        $hth    = (int) $hth;
        $hta    = (int) $hta;
        $actual = "HT: {$hth}-{$hta}";
        $sel    = $this->normTeam($selection);
        if ($sel === null) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid HT: {$selection}"];
        }
        $result = $hth > $hta ? '1' : ($hth < $hta ? '2' : 'x');
        $won    = $sel === $result;
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $actual,
            'notes'   => sprintf('HT %s: %s', $won ? 'won' : 'lost', $actual),
        ];
    }

    private function evalHtFt(string $selection, array $match): array
    {
        $hth = $match['halftime_home_goals'] ?? null;
        $hta = $match['halftime_away_goals'] ?? null;
        $fth = (int) $match['home_goals'];
        $fta = (int) $match['away_goals'];
        if ($hth === null || $hta === null) {
            return ['outcome' => Outcome::VOID, 'actual' => "FT: {$fth}-{$fta}", 'notes' => 'HT data missing'];
        }
        $hth    = (int) $hth;
        $hta    = (int) $hta;
        $actual = "HT: {$hth}-{$hta}, FT: {$fth}-{$fta}";
        if (! preg_match('/^(.+)[\/ ](.+)$/', trim($selection), $m)) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid HT/FT: {$selection}"];
        }
        $htPred = $this->normTeam(trim($m[1]));
        $ftPred = $this->normTeam(trim($m[2]));
        if ($htPred === null || $ftPred === null) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid HT/FT values"];
        }
        $htRes = $hth > $hta ? '1' : ($hth < $hta ? '2' : 'x');
        $ftRes = $fth > $fta ? '1' : ($fth < $fta ? '2' : 'x');
        $won   = ($htPred === $htRes && $ftPred === $ftRes);
        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $actual,
            'notes'   => sprintf('HT/FT %s: pred=%s/%s', $won ? 'won' : 'lost', $htPred, $ftPred),
        ];
    }

    private function evalAsianHandicap(string $selection, array $match): array
    {
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $actual = "{$h}-{$a}";
        if (! preg_match('/^(home|away|1|2|h|a)\s*([+-]?\d+\.?\d*)$/i', trim($selection), $m)) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid handicap: {$selection}"];
        }
        $team = $this->normTeam($m[1]);
        $line = (float) $m[2];
        if ($team === null || $team === 'x') {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid handicap team"];
        }
        $adjusted = $team === '1' ? ($h + $line) - $a : ($a + $line) - $h;
        if ($adjusted > 0) {
            $outcome = Outcome::WON;
        } elseif ($adjusted < 0) {
            $outcome = Outcome::LOST;
        } else {
            $outcome = Outcome::VOID;
        }
        return ['outcome' => $outcome, 'actual' => $actual, 'notes' => sprintf('Handicap %s %+.1f', $team, $line)];
    }

    private function evalDrawNoBet(string $selection, array $match): array
    {
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $actual = "{$h}-{$a}";
        if ($h === $a) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => 'DNB: void'];
        }
        $sel = $this->normTeam($selection);
        if ($sel === null || $sel === 'x') {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid DNB: {$selection}"];
        }
        $result = $h > $a ? '1' : '2';
        $won    = $sel === $result;
        return ['outcome' => $won ? Outcome::WON : Outcome::LOST, 'actual' => $actual, 'notes' => sprintf('DNB %s', $won ? 'won' : 'lost')];
    }

    private function evalDoubleChance(string $selection, array $match): array
    {
        // Step 1: Extract match result (full-time)
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $actual = "{$h}-{$a}";

        // Step 2: Determine actual match outcome
        // 1 = Home Win, X = Draw, 2 = Away Win
        if ($h > $a) {
            $matchResult = '1'; // Home won
        } elseif ($h < $a) {
            $matchResult = '2'; // Away won
        } else {
            $matchResult = 'X'; // Draw
        }

        // Step 3: Normalize selection to understand semantic meaning
        $normalizedSelection = $this->normalizeDoubleChanceSelection($selection);

        if ($normalizedSelection === null) {
            return [
                'outcome' => Outcome::VOID,
                'actual'  => $actual,
                'notes'   => "Invalid DC selection: {$selection}",
            ];
        }

        // Step 4: Check if bet won
        // The normalized selection is an array of winning outcomes
        // e.g., ['1', 'X'] for Home/Draw
        $won = in_array($matchResult, $normalizedSelection, true);

        // Step 5: Build readable description
        $selectionDesc = implode(' or ', array_map([$this, 'descTeam'], $normalizedSelection));

        return [
            'outcome' => $won ? Outcome::WON : Outcome::LOST,
            'actual'  => $actual,
            'notes'   => sprintf(
                'DC %s: %s (match result: %s)',
                $selectionDesc,
                $won ? 'won' : 'lost',
                $this->descTeam($matchResult)
            ),
        ];
    }

/**
 * Normalize double chance selection into array of winning outcomes.
 *
 * Handles various input formats and converts to semantic meaning:
 * - "Home/Draw", "1X", "home or draw" → ['1', 'X']
 * - "Home/Away", "12", "home or away" → ['1', '2']
 * - "Draw/Away", "X2", "draw or away" → ['X', '2']
 *
 * @param string $selection User's double chance selection
 * @return array|null Array of valid outcomes ['1', 'X', '2'] or null if invalid
 */
    private function normalizeDoubleChanceSelection(string $selection): ?array
    {
        // Clean and normalize input
        $clean = strtolower(trim($selection));
        $clean = str_replace(['/', '-', '_', ' or ', ' and '], '|', $clean);
        $clean = str_replace(' ', '', $clean);

        // Direct mapping of common formats
        $directMaps = [
            // Standard notation
            '1x'        => ['1', 'X'],
            'x1'        => ['1', 'X'],
            '12'        => ['1', '2'],
            '21'        => ['1', '2'],
            'x2'        => ['X', '2'],
            '2x'        => ['X', '2'],

            // Semantic formats (home/draw, etc.)
            'home|draw' => ['1', 'X'],
            'draw|home' => ['1', 'X'],
            'homedraw'  => ['1', 'X'],
            'drawhome'  => ['1', 'X'],
            'h|d'       => ['1', 'X'],
            'd|h'       => ['1', 'X'],

            'home|away' => ['1', '2'],
            'away|home' => ['1', '2'],
            'homeaway'  => ['1', '2'],
            'awayhome'  => ['1', '2'],
            'h|a'       => ['1', '2'],
            'a|h'       => ['1', '2'],

            'draw|away' => ['X', '2'],
            'away|draw' => ['X', '2'],
            'drawaway'  => ['X', '2'],
            'awaydraw'  => ['X', '2'],
            'd|a'       => ['X', '2'],
            'a|d'       => ['X', '2'],

            // Alternative formats
            '1ordraw'   => ['1', 'X'],
            'homeorx'   => ['1', 'X'],
            '1or2'      => ['1', '2'],
            'xor2'      => ['X', '2'],
        ];

        // Check direct mapping first
        if (isset($directMaps[$clean])) {
            return $directMaps[$clean];
        }

        // Try to extract from pipe-separated format
        if (str_contains($clean, '|')) {
            $parts = explode('|', $clean);
            if (count($parts) === 2) {
                $outcomes = [];
                foreach ($parts as $part) {
                    $normalized = $this->normTeam(trim($part));
                    if ($normalized !== null) {
                        $outcomes[] = $normalized;
                    }
                }

                if (count($outcomes) === 2) {
                    sort($outcomes); // Normalize order
                    return $outcomes;
                }
            }
        }

        // Invalid selection
        return null;
    }

    private function evalOddEven(string $selection, array $match): array
    {
        $h      = (int) $match['home_goals'];
        $a      = (int) $match['away_goals'];
        $total  = $h + $a;
        $actual = "{$total} goals ({$h}-{$a})";
        $pred   = match (strtolower(trim($selection))) {
            'odd', 'o'  => 'odd',
            'even', 'e' => 'even',
            default => null,
        };
        if ($pred === null) {
            return ['outcome' => Outcome::VOID, 'actual' => $actual, 'notes' => "Invalid odd/even: {$selection}"];
        }
        $isOdd = ($total % 2) === 1;
        $won   = ($pred === 'odd' && $isOdd) || ($pred === 'even' && ! $isOdd);
        return ['outcome' => $won ? Outcome::WON : Outcome::LOST, 'actual' => $actual, 'notes' => sprintf('%s %s', $pred, $won ? 'won' : 'lost')];
    }

    private function evalUnsupported(string $market, string $selection, array $match): array
    {
        Log::warning('[LEG EVALUATOR] Unsupported market', ['market' => $market, 'selection' => $selection]);
        return [
            'outcome' => Outcome::VOID,
            'actual'  => sprintf('%d-%d', $match['home_goals'], $match['away_goals']),
            'notes'   => "Unsupported market: {$market}",
        ];
    }

    private function normalizeMarket(string $market): string
    {
        // Remove spaces, underscores, "market" suffix
        $key = strtolower(str_replace([' ', '_', 'market'], '', trim($market)));
        return self::MARKET_MAP[$key] ?? strtoupper($market);
    }

    private function normTeam(?string $sel): ?string
    {
        if ($sel === null) {
            return null;
        }

        $map = [
            'home' => '1', '1' => '1', 'h' => '1',
            'draw' => 'x', 'x' => 'x', 'd' => 'x',
            'away' => '2', '2' => '2', 'a' => '2',
        ];
        return $map[strtolower(trim($sel))] ?? null;
    }

    private function descTeam(string $t): string
    {
        return match ($t) {
            '1'     => 'Home', 'x' => 'Draw', '2' => 'Away',
            default => $t,
        };
    }

    private function buildResult(GeneratedSlipLeg $leg, string $outcome, ?string $actualResult, string $notes): array
    {
        return [
            'match_id'      => (string) $leg->match_id,
            'market'        => $this->normalizeMarket($leg->market),
            'selection'     => $leg->selection,
            'odds'          => (float) $leg->odds,
            'outcome'       => $outcome,
            'actual_result' => $actualResult,
            'notes'         => $notes,
        ];
    }
}
