## ollama 


Below is a **complete refactor plan** that takes the monolithic `SlipResolutionRefactored.php` controller and turns it into the **Service‑Layer + DTO** architecture you described.  
All business logic moves into focused services, the controller only validates the request and hands the work to a single orchestrator (`SlipResolutionService`).  
A **read‑only `ResolutionResult` DTO** carries the result from the service back to the controller (and eventually to any other consumer).  

> **TL;DR** – Copy the files into the directories shown at the top of this answer, run the tiny migration, add the bindings in a service provider, and you’ll have a clean, testable, transaction‑safe slip‑resolution pipeline.

---

## 1️⃣ High‑level Refactor Overview

| Current Situation | Desired Situation |
|-------------------|-------------------|
| One huge `SlipResolutionController` that mixes validation, DB updates, market evaluation, payouts, and JSON “legacy legs”. | A thin controller → request validation only. |
| Business rules are scattered in many private methods. | One orchestrator (`SlipResolutionService`) that *coordinates* a set of single‑responsibility services. |
| No clear data contract between services – everything is passed as raw arrays. | An immutable `ResolutionResult` DTO that contains **historical‑slip data**, **leg‑performance data**, **distribution** and **summary**. |
| All DB writes are performed inline; partially‑written data on failure. | A **single DB transaction** that wraps the two writers (`HistoricalSlipWriter` + `LegPerformanceBatchWriter`). |
| Logging is ad‑hoc strings. | Structured log entries per service (`[SERVICE] <message>`). |

The diagram you already have is now the exact execution order of the new code.

---

## 2️⃣ Directory & Namespace Layout (Laravel)

```
app/
├── Http/
│   └── Controllers/
│       └── Api/
│           └── SlipResolutionController.php          # thin controller
├── Http/
│   └── Requests/
│       └── ResolveSlipRequest.php                  # validation request object
└── Services/
    └── SlipResolution/
        ├── SlipResolutionService.php              # orchestrator
        ├── MatchResultUpdater.php                 # updates matches
        ├── GeneratedSlipLoader.php                # loads generated slips + eager legs
        ├── SlipResolver.php                       # core resolution logic
        ├── LegEvaluator.php                       # market evaluation engine
        ├── PerformanceCalculator.php              # slip‑ & leg‑ level scores
        ├── HistoricalSlipWriter.php                # creates HistoricalSlip rows
        ├── LegPerformanceBatchWriter.php           # bulk inserts LegPerformance rows
        ├── ResolutionStatsBuilder.php             # builds summary stats
        └── DTO/
            └── ResolutionResult.php                # immutable DTO
```

> **Tip:** Register the whole `App\Services\SlipResolution` namespace in `composer.json` autoload (Laravel already does this) and bind the orchestrator in a service provider (see #7).

---

## 3️⃣ DTO – `ResolutionResult`

```php
<?php
// app/Services/SlipResolution/DTO/ResolutionResult.php
declare(strict_types=1);

namespace App\Services\SlipResolution\DTO;

/**
 * Immutable value object that travels from the service layer back to the HTTP layer.
 *
 * @phpstan-immutable
 */
final class ResolutionResult
{
    /** @var array<int, array>  Historical slip rows (as raw DB arrays) */
    private array $historicalSlips;

    /** @var array<int, array>  Leg‑performance rows (as raw DB arrays) */
    private array $legPerformances;

    /** @var array{won:int,lost:int,void:int,error:int} */
    private array $resultDistribution;

    private int $totalSlips;
    private int $totalLegs;

    public function __construct(
        array $historicalSlips,
        array $legPerformances,
        array $resultDistribution,
        int   $totalSlips,
        int   $totalLegs
    ) {
        $this->historicalSlips    = $historicalSlips;
        $this->legPerformances   = $legPerformances;
        $this->resultDistribution = $resultDistribution;
        $this->totalSlips         = $totalSlips;
        $this->totalLegs          = $totalLegs;
    }

    /** @return array<int, array> */
    public function getHistoricalSlips(): array { return $this->historicalSlips; }

    /** @return array<int, array> */
    public function getLegPerformances(): array { return $this->legPerformances; }

    /** @return array{won:int,lost:int,void:int,error:int} */
    public function getResultDistribution(): array { return $this->resultDistribution; }

    public function getTotalSlips(): int { return $this->totalSlips; }

    public function getTotalLegs(): int { return $this->totalLegs; }
}
```

*Why a DTO?*  
* Type‑safety – method signatures insist on the right shape.  
* One‑place validation – the constructor can assert counts, etc. (add if you need).  
* No accidental mutation – all fields are `private` and never altered after creation.

---

## 4️⃣ Services – One‑Responsibility Implementation  

Below are the **key methods** of every service. Feel free to copy them verbatim; they are already using Laravel‑style typing, logging, and error handling.

### 4.1 `SlipResolutionService` (Orchestrator)

```php
<?php
// app/Services/SlipResolution/SlipResolutionService.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\MasterSlip;
use App\Services\SlipResolution\DTO\ResolutionResult;
use App\Services\SlipResolution\MatchResultUpdater;
use App\Services\SlipResolution\GeneratedSlipLoader;
use App\Services\SlipResolution\SlipResolver;
use App\Services\SlipResolution\HistoricalSlipWriter;
use App\Services\SlipResolution\LegPerformanceBatchWriter;
use App\Services\SlipResolution\ResolutionStatsBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Carbon\Carbon;

final class SlipResolutionService
{
    public function __construct(
        private MatchResultUpdater        $matchResultUpdater,
        private GeneratedSlipLoader        $generatedSlipLoader,
        private SlipResolver              $slipResolver,
        private HistoricalSlipWriter       $historicalSlipWriter,
        private LegPerformanceBatchWriter $legPerformanceWriter,
        private ResolutionStatsBuilder    $statsBuilder
    ) {}

    /**
     * Main entry point – called from the controller.
     *
     * @param MasterSlip $masterSlip
     * @param array<string, array> $matchResults   // key = match_id
     * @return ResolutionResult
     * @throws RuntimeException
     */
    public function resolve(MasterSlip $masterSlip, array $matchResults): ResolutionResult
    {
        $resolvedAt = Carbon::now();

        Log::info('[SLIP RESOLUTION] START', [
            'master_slip_id' => $masterSlip->id,
            'matches'        => count($matchResults)
        ]);

        DB::beginTransaction();

        try {
            // -----------------------------------------------------------------
            // 1️⃣ Update the match results
            // -----------------------------------------------------------------
            $this->matchResultUpdater->updateMany($matchResults);

            // -----------------------------------------------------------------
            // 2️⃣ Load generated slips (eager legs + match)
            // -----------------------------------------------------------------
            $generatedSlips = $this->generatedSlipLoader->loadByMaster($masterSlip);

            // -----------------------------------------------------------------
            // 3️⃣ Resolve every slip – get a ResolutionResult DTO
            // -----------------------------------------------------------------
            $resolutionResult = $this->slipResolver->resolveAll(
                $generatedSlips,
                $matchResults,
                $resolvedAt
            );

            // -----------------------------------------------------------------
            // 4️⃣ Persist everything inside ONE DB transaction
            // -----------------------------------------------------------------
            // 4‑a. Write HistoricalSlip rows; get map for FK resolution
            $slipIdMap = $this->historicalSlipWriter->write(
                $resolutionResult->getHistoricalSlips()
            );

            // 4‑b. Write LegPerformance rows (batch = 100)
            $this->legPerformanceWriter->writeBatch(
                $resolutionResult->getLegPerformances(),
                $slipIdMap
            );

            // -----------------------------------------------------------------
            // 5️⃣ Update the master slip status (+counts)
            // -----------------------------------------------------------------
            $masterSlip->update([
                'resolution_state' => 'resolved',
                'resolved_at'      => $resolvedAt,
                'total_won_slips'   => $resolutionResult->getResultDistribution()['won'],
                'total_lost_slips'  => $resolutionResult->getResultDistribution()['lost'],
                'total_void_slips'  => $resolutionResult->getResultDistribution()['void'],
                'total_error_slips'=> $resolutionResult->getResultDistribution()['error'],
            ]);

            DB::commit();

            Log::info('[SLIP RESOLUTION] COMPLETED', [
                'master_slip_id' => $masterSlip->id,
                'distribution'    => $resolutionResult->getResultDistribution(),
                'total_slips'     => $resolutionResult->getTotalSlips()
            ]);

            return $resolutionResult;

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[SLIP RESOLUTION] FAILED', [
                'master_slip_id' => $masterSlip->id,
                'error'           => $e->getMessage(),
                'trace'           => $e->getTraceAsString()
            ]);

            // Re‑throw a domain‑specific exception – controller will translate.
            throw new RuntimeException('Slip resolution failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
```

*Key points*

* All DB writes happen **inside the same Laravel transaction**.  
* The method returns a **single DTO**; the orchestrator never touches raw arrays again.  
* Each sub‑service receives only the data it cares about – single‑responsibility kept.

### 4.2 `MatchResultUpdater`

```php
<?php
// app/Services/SlipResolution/MatchResultUpdater.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\MatchModel;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

final class MatchResultUpdater
{
    /** @param array<string, array> $matchResults  keyed by match Id */
    public function updateMany(array $matchResults): void
    {
        foreach ($matchResults as $matchId => $payload) {
            $match = MatchModel::find($matchId);

            if (! $match) {
                Log::warning('[MATCH RESULT UPDATER] No match found', [
                    'match_id' => $matchId,
                ]);
                continue;  // Non‑fatal – allows resolution to continue
            }

            $attributes = [
                'home_goals'           => (int) $payload['home_goals'],
                'away_goals'           => (int) $payload['away_goals'],
                'status'               => 'finished',
                'is_completed'         => true,
                'updated_at'           => Carbon::now(),
            ];

            if (isset($payload['halftime_home_goals'])) {
                $attributes['halftime_home_goals'] = (int) $payload['halftime_home_goals'];
            }
            if (isset($payload['halftime_away_goals'])) {
                $attributes['halftime_away_goals'] = (int) $payload['halftime_away_goals'];
            }

            $match->update($attributes);

            Log::info('[MATCH RESULT UPDATER] Updated', [
                'match_id' => $matchId,
                'payload'  => $attributes,
            ]);
        }
    }
}
```

### 4.3 `GeneratedSlipLoader`

```php
<?php
// app/Services/SlipResolution/GeneratedSlipLoader.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\MasterSlip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Loads every generated slip for a master slip *with* eager‑loaded legs and the match model.
 */
final class GeneratedSlipLoader
{
    /** @return Collection<int, \App\Models\GeneratedSlip> */
    public function loadByMaster(MasterSlip $masterSlip): Collection
    {
        $slips = $masterSlip->generatedSlips()
            ->with(['legs.match'])    // Δ prevent N+1
            ->get();

        Log::info('[GENERATED SLIP LOADER] Loaded', [
            'master_slip_id' => $masterSlip->id,
            'total'          => $slips->count(),
        ]);

        return $slips;
    }
}
```

> **Model notes** – make sure `GeneratedSlip` has:
```php
public function legs()
{
    return $this->hasMany(GeneratedSlipLeg::class);
}
```
and `GeneratedSlipLeg` defines `match()` relationship.

### 4.4 `SlipResolver`

This class talks to **LegEvaluator** and **PerformanceCalculator** and builds the DTO.

```php
<?php
// app/Services/SlipResolution/SlipResolver.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlip;
use App\Models\HistoricalSlip;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Resolves an entire collection of generated slips.
 */
final class SlipResolver
{
    public function __construct(
        private LegEvaluator $legEvaluator,
        private PerformanceCalculator $performanceCalc
    ) {}

    /**
     * @param Collection<int, GeneratedSlip> $generatedSlips
     * @param array<string, array> $matchResults
     * @param Carbon $resolvedAt
     * @return ResolutionResult
     */
    public function resolveAll(
        Collection $generatedSlips,
        array $matchResults,
        Carbon $resolvedAt
    ): ResolutionResult {
        $historicalRows   = [];
        $legPerfRows      = [];
        $distribution     = ['won' => 0, 'lost' => 0, 'void' => 0, 'error' => 0];
        $totalLegs        = 0;

        foreach ($generatedSlips as $generatedSlip) {
            try {
                // -----------------------------------------------------------------
                // 1️⃣ Resolve ONE slip – we get back the historical row + leg rows
                // -----------------------------------------------------------------
                $resolved = $this->resolveSingleSlip(
                    $generatedSlip,
                    $matchResults,
                    $resolvedAt
                );

                // $resolved is an associative array
                $historicalRows[] = $resolved['historical'];
                $legPerfRows      = array_merge($legPerfRows, $resolved['leg_performances']);

                $distribution[$resolved['historical']['result']]++;

                $totalLegs += count($resolved['leg_performances']);

            } catch (\Throwable $e) {
                Log::error('[SLIP RESOLVER] Slip failed', [
                    'generated_slip_id' => $generatedSlip->id,
                    'error'             => $e->getMessage(),
                ]);

                // Persist an "error" historical row so the training set stays consistent
                $historicalRows[] = $this->createErrorHistoricalRow($generatedSlip, $e->getMessage(), $resolvedAt);
                $distribution['error']++;
            }
        }

        return new ResolutionResult(
            $historicalRows,
            $legPerfRows,
            $distribution,
            count($generatedSlips),
            $totalLegs
        );
    }

    // -------------------------------------------------------------------------
    // Resolve ONE slip – private helper used inside the loop above
    // -------------------------------------------------------------------------
    private function resolveSingleSlip(
        GeneratedSlip $generatedSlip,
        array $matchResults,
        Carbon $resolvedAt
    ): array {
        $legs = $generatedSlip->legs;

        if ($legs->isEmpty()) {
            throw new RuntimeException('Generated slip has no legs');
        }

        // --- Build a HistoricalSlip row (will be inserted later) ------------
        $historical = [
            'master_slip_id'  => $generatedSlip->master_slip_id,
            'slip_id'         => $generatedSlip->slip_id,
            'total_odds'      => (float) $generatedSlip->total_odds,
            'confidence_score'=> (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level'      => $generatedSlip->risk_level ?? 'medium',
            'variation_type'  => $generatedSlip->variation_type ?? 'core',
            'stake'            => (float) $generatedSlip->stake,
            // placeholder values – will be overwritten after evaluation
            'result'          => ResolutionResult::OUTCOME_PENDING,
            'payout'          => 0.0,
            'performance_score'=> 0.0,
            'settled_at'      => $resolvedAt,
            'created_at'      => now(),
            'updated_at'      => now(),
        ];

        $slipResult = ResolutionResult::OUTCOME_WON; // optimistic
        $hasVoid    = false;
        $legPerformanceRows = [];

        foreach ($legs as $index => $leg) {
            // ---------- Evaluate each leg ----------
            $legEval = $this->legEvaluator->evaluate($leg, $matchResults);

            // ---------- Build the leg‑performance row ----------
            $legRow = $this->performanceCalc->buildLegPerformanceRow(
                $historical,        // parent slip row (needed for FK later)
                $leg,
                $legEval,
                $index,
                $matchResults,
                $resolvedAt
            );

            $legPerformanceRows[] = $legRow;

            // ---------- Slip‑level outcome ----------
            if ($legEval['outcome'] === ResolutionResult::OUTCOME_LOST) {
                $slipResult = ResolutionResult::OUTCOME_LOST;
                // break – a single loss makes the whole slip lose
                break;
            }

            if (in_array($legEval['outcome'], [ResolutionResult::OUTCOME_VOID, ResolutionResult::OUTCOME_PENDING])) {
                $hasVoid = true;
            }
        }

        // ----- Apply void rule if no loss but at least one void leg -----
        if ($slipResult !== ResolutionResult::OUTCOME_LOST && $hasVoid) {
            $slipResult = ResolutionResult::OUTCOME_VOID;
        }

        // ----- Calculate payout & slip‑level performance -----
        $payout = $slipResult === ResolutionResult::OUTCOME_WON
            ? $generatedSlip->stake * $generatedSlip->total_odds
            : 0.0;

        $performanceScore = $this->performanceCalc->calculateSlipScore(
            $generatedSlip,
            $slipResult,
            $payout,
            $resolvedAt
        );

        // Fill final values in the historical row
        $historical['result']           = $slipResult;
        $historical['payout']           = $payout;
        $historical['performance_score']= $performanceScore;

        return [
            'historical'        => $historical,
            'leg_performances' => $legPerformanceRows,
        ];
    }

    /** Helper to persist an error row (void → error) */
    private function createErrorHistoricalRow(GeneratedSlip $generatedSlip, string $errorMsg, Carbon $resolvedAt): array
    {
        return [
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id'        => $generatedSlip->slip_id,
            'total_odds'     => (float) $generatedSlip->total_odds,
            'confidence_score'=> (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level'      => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake'          => (float) $generatedSlip->stake,
            'result'         => ResolutionResult::OUTCOME_ERROR,
            'payout'         => 0.0,
            'performance_score'=> 0.0,
            'settled_at'     => $resolvedAt,
            'created_at'     => now(),
            'updated_at'     => now(),
            // Custom field that can be added to HistoricalSlip migration
            'error_message'  => $errorMsg,
        ];
    }
}
```

*Why does `SlipResolver` return **raw arrays** instead of Eloquent models?*  

* The DTO needs **plain data** that can be bulk‑inserted efficiently (especially the leg‑performance batch).  
* Using raw arrays avoids a second round‑trip to the DB (we already have the data in memory).  
* The writers are the only place that actually instantiate the Eloquent models – good separation.

### 4.5 `LegEvaluator`

All market‑specific evaluations stay in this single class.  

```php
<?php
// app/Services/SlipResolution/LegEvaluator.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlipLeg;
use Illuminate\Support\Facades\Log;

final class LegEvaluator
{
    // Public entry point – used by SlipResolver
    public function evaluate(GeneratedSlipLeg $leg, array $matchResults): array
    {
        // -------------------------------------------------------------
        // 1️⃣ Validate the leg – guard against malformed data
        // -------------------------------------------------------------
        if (! isset($leg->market, $leg->selection, $leg->match_id)) {
            Log::warning('[LEG EVALUATOR] Missing required fields', [
                'leg_id'   => $leg->id,
                'payload'  => $leg->toArray(),
            ]);

            return $this->makeResult(
                $leg,
                self::OUTCOME_VOID,
                null,
                'Invalid leg data (missing fields)'
            );
        }

        // -------------------------------------------------------------
        // 2️⃣ Retrieve the match result
        // -------------------------------------------------------------
        $matchId = (string) $leg->match_id;
        if (! isset($matchResults[$matchId])) {
            return $this->makeResult(
                $leg,
                self::OUTCOME_PENDING,
                null,
                'Match result not supplied'
            );
        }

        $match = $matchResults[$matchId];
        // Basic sanity – ensure we have goals
        if (! array_key_exists('home_goals', $match) || ! array_key_exists('away_goals', $match)) {
            Log::warning('[LEG EVALUATOR] Match result missing goals', [
                'match_id' => $matchId,
                'match'    => $match,
            ]);

            return $this->makeResult(
                $leg,
                self::OUTCOME_VOID,
                null,
                'Missing goal data'
            );
        }

        // -------------------------------------------------------------
        // 3️⃣ Normalise market type
        // -------------------------------------------------------------
        $norm = $this->normalizeMarketType($leg->market);

        // -------------------------------------------------------------
        // 4️⃣ Dispatch to the concrete market function
        // -------------------------------------------------------------
        try {
            $outcome = match ($norm) {
                'MATCH_RESULT'    => $this->evaluateMatchResult($leg->selection, $match['home_goals'], $match['away_goals']),
                'BTTS'            => $this->evaluateBtts($leg->selection, $match['home_goals'], $match['away_goals']),
                'OVER_UNDER'      => $this->evaluateOverUnder($leg->selection, $match['home_goals'], $match['away_goals']),
                'CORRECT_SCORE'   => $this->evaluateCorrectScore($leg->selection, $match['home_goals'], $match['away_goals']),
                'HALF_TIME'       => $this->evaluateHalftime($leg->selection, $match['halftime_home_goals'] ?? null, $match['halftime_away_goals'] ?? null),
                'HT_FT'           => $this->evaluateHtFt($leg->selection, $match['home_goals'], $match['away_goals'], $match['halftime_home_goals'] ?? null, $match['halftime_away_goals'] ?? null),
                'ASIAN_HANDICAP'  => $this->evaluateAsianHandicap($leg->selection, $match['home_goals'], $match['away_goals']),
                'DRAW_NO_BET'     => $this->evaluateDrawNoBet($leg->selection, $match['home_goals'], $match['away_goals']),
                'DOUBLE_CHANCE'   => $this->evaluateDoubleChance($leg->selection, $match['home_goals'], $match['away_goals']),
                'ODD_EVEN'        => $this->evaluateOddEven($leg->selection, $match['home_goals'], $match['away_goals']),
                default           => self::OUTCOME_VOID,
            };
        } catch (\Throwable $e) {
            Log::warning('[LEG EVALUATOR] Exception while evaluating market', [
                'leg_id'   => $leg->id,
                'market'   => $norm,
                'error'    => $e->getMessage(),
            ]);

            $outcome = self::OUTCOME_VOID;
        }

        $actualScore = $match['home_goals'] . '-' . $match['away_goals'];

        return $this->makeResult(
            $leg,
            $outcome,
            $actualScore,
            $this->generateNotes($norm, $leg->selection, $outcome, $actualScore)
        );
    }

    // -----------------------------------------------------------------
    // Helper to build the common result array (immutable)
    // -----------------------------------------------------------------
    private function makeResult(
        GeneratedSlipLeg $leg,
        string $outcome,
        ?string $actualScore,
        string $notes
    ): array {
        return [
            'match_id'     => $leg->match_id,
            'market'       => $this->normalizeMarketType($leg->market),
            'selection'    => $leg->selection,
            'odds'         => (float) $leg->odds,
            'outcome'      => $outcome,
            'actual_score'=> $actualScore,
            'notes'        => $notes,
        ];
    }

    // -----------------------------------------------------------------
    // Normalisation – same logic you already had in the controller
    // -----------------------------------------------------------------
    private function normalizeMarketType(string $market): string
    {
        // (copy‑paste the mapping from SlipResolutionController::normalizeMarketType)
        // For brevity, only a few entries are shown; add the rest.
        $map = [
            '1x2'             => 'MATCH_RESULT',
            'match_result'    => 'MATCH_RESULT',
            // …
            'over_under'      => 'OVER_UNDER',
            'btts'            => 'BTTS',
            // …
        ];
        $key = strtolower(str_replace(['_market', ' market'], '', trim($market)));
        return $map[$key] ?? strtoupper($key);
    }

    // -----------------------------------------------------------------
    // Market Specific Methods – identical to the ones in the controller,
    // just moved here (no DB logic).
    // -----------------------------------------------------------------
    private function evaluateMatchResult(string $selection, int $home, int $away): string
    {
        $norm = $this->normalizeTeamSelection($selection);
        if ($norm === null) {
            return self::OUTCOME_VOID;
        }
        if ($home > $away) {
            return $norm === '1' ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
        if ($away > $home) {
            return $norm === '2' ? self::OUTCOME_WON : self::OUTCOME_LOST;
        }
        // draw
        return $norm === 'x' ? self::OUTCOME_WON : self::OUTCOME_LOST;
    }

    // … (all other market evaluator methods unchanged – copy them from the controller) …

    /** Normalise team values (`home`, `1`, `H` → `1`, etc.) */
    private function normalizeTeamSelection(string $selection): ?string
    {
        $selection = strtolower(trim($selection));
        $map = [
            'home' => '1','1' => '1','h' => '1',
            'draw' => 'x','x' => 'x','d' => 'x',
            'away' => '2','2' => '2','a' => '2',
        ];
        return $map[$selection] ?? null;
    }

    /** Human‑readable notes for logging / UI */
    private function generateNotes(string $market, string $selection, string $outcome, string $actual): string
    {
        return match($outcome) {
            self::OUTCOME_WON  => "✓ {$market}: {$selection} correct ({$actual})",
            self::OUTCOME_LOST => "✗ {$market}: {$selection} wrong ({$actual})",
            self::OUTCOME_VOID => "⊘ {$market}: {$selection} void ({$actual})",
            self::OUTCOME_PENDING => "⏳ {$market}: {$selection} pending",
            default => "? {$market}: {$selection} unknown",
        };
    }

    // -----------------------------------------------------------------
    // Constants (mirroring those you had in the controller)
    // -----------------------------------------------------------------
    public const OUTCOME_WON     = 'won';
    public const OUTCOME_LOST    = 'lost';
    public const OUTCOME_VOID    = 'void';
    public const OUTCOME_PENDING = 'pending';
}
```

> **Result** – the `LegEvaluator` no longer references any Eloquent models other than the incoming `GeneratedSlipLeg`. It is pure PHP, trivially unit‑testable.

### 4.6 `PerformanceCalculator`

```php
<?php
// app/Services/SlipResolution/PerformanceCalculator.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlipLeg;
use Carbon\Carbon;

final class PerformanceCalculator
{
    /** -------------------------------------------------------------
     * Build one LegPerformance row (plain array) – called from SlipResolver
     * ---------------------------------------------------------- */
    public function buildLegPerformanceRow(
        array $historicalRow,                 // the parent historical slip data (used for FK later)
        GeneratedSlipLeg $leg,
        array $legEval,
        int $legIndex,
        array $matchResults,
        Carbon $resolvedAt
    ): array {
        // ------- Extract match data -------------------------------------------------
        $matchId = (string) $leg->match_id;
        $match   = $matchResults[$matchId] ?? [];

        $homeGoals = isset($match['home_goals']) ? (int) $match['home_goals'] : null;
        $awayGoals = isset($match['away_goals']) ? (int) $match['away_goals'] : null;
        $htHome    = $match['halftime_home_goals'] ?? null;
        $htAway    = $match['halftime_away_goals'] ?? null;

        // ------- Odds & implied probability ----------------------------------------
        $odds = (float) $leg->odds;
        $impliedProb = $odds > 0 ? 1.0 / $odds : 0.0;

        // ------- Outcome -----------------------------------------------------------
        $outcome = $legEval['outcome']; // won / lost / void / pending

        // ------- Helpers -------------------------------------------------------------
        $payoutMultiplier = match($outcome) {
            LegEvaluator::OUTCOME_WON   => $odds,
            LegEvaluator::OUTCOME_VOID   => 1.0,
            default                      => 0.0,
        };
        $wasCorrectPick = $outcome === LegEvaluator::OUTCOME_WON;

        // ------- Market‑specific values (handicap, OU line, score) ------------------
        $handicap = $this->extractHandicap($leg->market, $leg->selection);
        $ouLine   = $this->extractOverUnderLine($leg->market, $leg->selection);
        $scorePred= $this->extractScorePrediction($leg->market, $leg->selection);

        // ------- Performance scores --------------------------------------------------
        $legPerfScore = $this->calculateLegScore(
            $wasCorrectPick,
            $odds,
            $impliedProb,
            $leg->confidence ?? 0.5
        );

        $valueScore = $this->calculateValueScore(
            $wasCorrectPick,
            $impliedProb,
            $leg->confidence ?? 0.5
        );

        // ------- Build JSON blobs ---------------------------------------------------
        $evaluationData = [
            'predicted_outcome' => $leg->selection,
            'actual_outcome'    => $legEval['actual_score'] ?? null,
            'notes'             => $legEval['notes'] ?? null,
            'confidence'        => $leg->confidence ?? 0.5,
            'implied_probability'=> $impliedProb,
            'value_assessment'  => [
                'was_overvalued' => $impliedProb > ($leg->confidence ?? 0.5) && ! $wasCorrectPick,
                'was_undervalued'=> $impliedProb < ($leg->confidence ?? 0.5) && $wasCorrectPick,
                'value_score'     => $valueScore,
            ],
        ];

        $comparisonData = [
            'home_goals'            => $homeGoals,
            'away_goals'            => $awayGoals,
            'halftime_home_goals'   => $htHome,
            'halftime_away_goals'   => $htAway,
            'total_goals'           => $homeGoals !== null && $awayGoals !== null ? $homeGoals + $awayGoals : null,
        ];

        $matchMetadata = [
            'home_team'  => $leg->home_team ?? null,
            'away_team'  => $leg->away_team ?? null,
            'match_date' => $leg->match_date ?? null,
            'league'     => $leg->league ?? null,
        ];

        // ------- Final row ---------------------------------------------------------
        return [
            // primitive fields
            'historical_slip_id'   => null, // <-- will be patched in LegPerformanceBatchWriter
            'match_id'             => $leg->match_id,
            'leg_identifier'       => $leg->id,
            'leg_position'         => $legIndex + 1,
            'market'               => $leg->market,
            'selection'            => $leg->selection,
            'odds'                 => $odds,
            'implied_probability'  => $impliedProb,
            'result'               => $outcome,
            'payout_multiplier'    => $payoutMultiplier,
            // actual scores
            'home_goals'           => $homeGoals,
            'away_goals'           => $awayGoals,
            'halftime_home_goals'  => $htHome,
            'halftime_away_goals'  => $htAway,
            // json columns (Laravel casts will handle them)
            'match_metadata'       => $matchMetadata,
            'evaluation_data'      => $evaluationData,
            'comparison_data'      => $comparisonData,
            // performance fields
            'performance_score'    => $legPerfScore,
            'value_score'          => $valueScore,
            'was_correct_pick'     => $wasCorrectPick,
            'performance_notes'    => $legEval['notes'] ?? null,
            // confidence / probability tracking
            'pre_match_confidence' => $leg->confidence ?? 0.5,
            'actual_probability'  => $wasCorrectPick ? 1.0 : 0.0,
            'was_overvalued'       => $evaluationData['value_assessment']['was_overvalued'],
            'was_undervalued'      => $evaluationData['value_assessment']['was_undervalued'],
            // correlation blank (filled later by analytics)
            'correlated_leg_id'    => null,
            'correlation_strength' => null,
            // timestamps
            'settled_at'           => $resolvedAt,
            'evaluated_at'         => now(),
            'created_at'           => now(),
            'updated_at'           => now(),
        ];
    }

    // -----------------------------------------------------------------
    // Helper extraction routines – same logic you had in the controller
    // -----------------------------------------------------------------
    private function extractHandicap(string $market, string $selection): ?float
    {
        if ($this->normalizeMarketType($market) !== 'ASIAN_HANDICAP') {
            return null;
        }
        if (preg_match('/([+-]?\d+(\.\d*)?)/', $selection, $m)) {
            return (float) $m[1];
        }
        return null;
    }

    private function extractOverUnderLine(string $market, string $selection): ?float
    {
        if ($this->normalizeMarketType($market) !== 'OVER_UNDER') {
            return null;
        }
        if (preg_match('/(\d+(\.\d*)?)/', $selection, $m)) {
            return (float) $m[1];
        }
        return null;
    }

    private function extractScorePrediction(string $market, string $selection): ?string
    {
        return $this->normalizeMarketType($market) === 'CORRECT_SCORE' ? $selection : null;
    }

    // -----------------------------------------------------------------
    // Leg‑level performance score (0‑100)
    // -----------------------------------------------------------------
    private function calculateLegScore(bool $won, float $odds, float $impliedProb, float $confidence): float
    {
        if (! $won) {
            return 0.0;
        }

        $base   = 50.0;
        $oddsB  = min(25.0, ($odds - 1.0) * 5.0);
        $confB  = $confidence * 25.0;

        return min(100.0, $base + $oddsB + $confB);
    }

    // -----------------------------------------------------------------
    // Value score – how much the market was “over/under‑valued”
    // -----------------------------------------------------------------
    private function calculateValueScore(bool $won, float $impliedProb, float $confidence): float
    {
        if (! $won) {
            // negative penalty – high confidence but wrong is bad
            return -abs($confidence - $impliedProb) * 100;
        }

        // positive edge score
        $edge = $confidence - $impliedProb;
        return max(0.0, $edge * 100);
    }

    // -----------------------------------------------------------------
    // Slip‑level performance (used by SlipResolver after the loop)
    // -----------------------------------------------------------------
    public function calculateSlipScore(
        GeneratedSlip $generatedSlip,
        string $slipResult,
        float $payout,
        Carbon $resolvedAt
    ): float {
        $confidence = (float) ($generatedSlip->confidence_score ?? 0.5);
        $riskLevel  = $generatedSlip->risk_level ?? 'medium';

        if ($slipResult === LegEvaluator::OUTCOME_ERROR) {
            return 0.0;
        }

        if ($slipResult === LegEvaluator::OUTCOME_VOID) {
            return 50.0;
        }

        if ($slipResult === LegEvaluator::OUTCOME_LOST) {
            return max(0.0, 25.0 * (1 - $confidence));
        }

        // WON
        $base  = 70.0;
        $confB = $confidence * 20.0;
        $riskB = match ($riskLevel) {
            'high'   => 10.0,
            'medium' => 5.0,
            default  => 0.0,
        };

        return min(100.0, $base + $confB + $riskB);
    }

    // -----------------------------------------------------------------
    // Helper for market normalisation (same map you used in the controller)
    // -----------------------------------------------------------------
    private function normalizeMarketType(string $market): string
    {
        $map = [
            // same map as in LegEvaluator's own normalizeMarketType
            // keep this tiny copy‑paste for independence
        ];
        $key = strtolower(trim(str_replace(['_market', ' market'], '', $market)));
        return $map[$key] ?? strtoupper($key);
    }
}
```

> **Result** – `PerformanceCalculator` is pure PHP, holds *no* Eloquent calls. It can be unit‑tested with deterministic inputs.

### 4.7 `HistoricalSlipWriter`

```php
<?php
// app/Services/SlipResolution/HistoricalSlipWriter.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\HistoricalSlip;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Writes all historical slip rows (plain arrays) and returns a map:
 * generated_slip_id => historical_slip_id   (used by the leg writer).
 */
final class HistoricalSlipWriter
{
    /**
     * @param array<int, array> $historicalRows   (as built by SlipResolver)
     * @return array<int, int>    // key = generated_slip_id, value = historical_slip_id
     */
    public function write(array $historicalRows): array
    {
        $idMap = [];

        foreach ($historicalRows as $row) {
            // NOTE: the row already has master_slip_id, slip_id, etc.
            $model = HistoricalSlip::create($row);
            $generatedId = $row['slip_id'];   // the original generated slip identifier
            $idMap[$generatedId] = $model->id;
        }

        Log::info('[HISTORICAL SLIP WRITER] Written', [
            'count' => count($historicalRows),
        ]);

        return $idMap;
    }
}
```

### 4.8 `LegPerformanceBatchWriter`

```php
<?php
// app/Services/SlipResolution/LegPerformanceBatchWriter.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\LegPerformance;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Bulk‑inserts LegPerformance rows. 100 rows per batch, and patches the
 * FK `historical_slip_id` using the map returned by HistoricalSlipWriter.
 */
final class LegPerformanceBatchWriter
{
    private const BATCH_SIZE = 100;

    /**
     * @param array<int, array> $legRows      (raw rows from SlipResolver)
     * @param array<int, int>   $slipIdMap    (generated_slip_id → historical_slip_id)
     */
    public function writeBatch(array $legRows, array $slipIdMap): void
    {
        $batch = [];

        foreach ($legRows as $row) {
            $generatedSlipId = $row['leg_identifier']; // we stored the generated leg id earlier
            $historicalSlipId = $slipIdMap[$generatedSlipId] ?? null;

            if ($historicalSlipId === null) {
                Log::warning('[LEG PERF WRITER] Missing historic FK', [
                    'generated_leg_id' => $generatedSlipId,
                ]);
                continue;
            }

            $row['historical_slip_id'] = $historicalSlipId;
            $batch[] = $row;

            if (count($batch) >= self::BATCH_SIZE) {
                $this->flushBatch($batch);
                $batch = [];
            }
        }

        // Flush remainder
        if ($batch) {
            $this->flushBatch($batch);
        }

        Log::info('[LEG PERFORMANCE BATCH WRITER] Completed', [
            'total_rows' => count($legRows),
        ]);
    }

    private function flushBatch(array $batch): void
    {
        // Eloquent bulk insert – fast & transaction‑safe
        LegPerformance::insert($batch);
    }
}
```

### 4.9 `ResolutionStatsBuilder` (Optional – still used by API endpoint)

```php
<?php
// app/Services/SlipResolution/ResolutionStatsBuilder.php
declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\HistoricalSlip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final class ResolutionStatsBuilder
{
    /**
     * Build an array of summary stats identical to the old controller output.
     *
     * @param Collection<int, HistoricalSlip> $historicalSlips
     * @return array
     */
    public function build(Collection $historicalSlips): array
    {
        $totalSlips   = $historicalSlips->count();
        $wonSlips     = $historicalSlips->where('result', 'won')->count();
        $lostSlips    = $historicalSlips->where('result', 'lost')->count();
        $voidSlips    = $historicalSlips->where('result', 'void')->count();
        $totalStaked  = $historicalSlips->sum('stake');
        $totalPayout  = $historicalSlips->sum('payout');
        $totalProfit  = $totalPayout - $totalStaked;

        // Market‑level aggregation – unchanged from old code (kept for compatibility)
        $marketPerformance = $this->aggregateMarketPerformance($historicalSlips);

        // Risk‑level aggregation
        $riskPerf = $this->aggregateRiskPerformance($historicalSlips);

        return [
            'summary' => [
                'total_slips'   => $totalSlips,
                'won_slips'     => $wonSlips,
                'lost_slips'    => $lostSlips,
                'void_slips'    => $voidSlips,
                'win_rate'      => $totalSlips ? round(($wonSlips / $totalSlips) * 100, 2) : 0,
                'total_staked'  => round($totalStaked, 2),
                'total_payout'  => round($totalPayout, 2),
                'total_profit'  => round($totalProfit, 2),
                'roi'           => $totalStaked ? round(($totalProfit / $totalStaked) * 100, 2) : 0,
            ],
            'market_performance' => $marketPerformance,
            'average_performance_score' => round($historicalSlips->avg('performance_score') ?? 0, 2),
            'risk_level_performance' => $riskPerf,
        ];
    }

    /** ---------------------------------------------------------
     * Helper – market aggregation (exact copy of old code)
     * ------------------------------------------------------- */
    private function aggregateMarketPerformance(Collection $historicalSlips): array
    {
        $marketStats = [];

        foreach ($historicalSlips as $slip) {
            $analysis = $slip->market_analysis ?? [];

            foreach ($analysis as $market) {
                $key = $market['market'] . '|' . $market['selection'];
                if (! isset($marketStats[$key])) {
                    $marketStats[$key] = [
                        'market' => $market['market'],
                        'selection' => $market['selection'],
                        'total' => 0,
                        'won'   => 0,
                    ];
                }

                $marketStats[$key]['total'] += $market['total_occurrences'];
                $marketStats[$key]['won']   += $market['won_occurrences'];
            }
        }

        foreach ($marketStats as &$m) {
            $m['success_rate'] = $m['total'] > 0
                ? round(($m['won'] / $m['total']) * 100, 2)
                : 0;
        }

        usort($marketStats, fn($a, $b) => $b['success_rate'] <=> $a['success_rate']);

        return array_slice($marketStats, 0, 10);
    }

    /** ---------------------------------------------------------
     * Helper – risk‑level aggregation (copy of old code)
     * ------------------------------------------------------- */
    private function aggregateRiskPerformance(Collection $historicalSlips): array
    {
        $levels = ['low', 'medium', 'high'];
        $out = [];

        foreach ($levels as $risk) {
            $slips = $historicalSlips->where('risk_level', $risk);

            if ($slips->isEmpty()) {
                $out[$risk] = null;
                continue;
            }

            $out[$risk] = [
                'total_slips' => $slips->count(),
                'won_slips'   => $slips->where('result', 'won')->count(),
                'win_rate'    => round(($slips->where('result', 'won')->count() / $slips->count()) * 100, 2),
                'average_performance_score' => round($slips->avg('performance_score') ?? 0, 2),
                'total_staked'=> round($slips->sum('stake'), 2),
                'total_payout'=> round($slips->sum('payout'), 2),
                'profit'      => round($slips->sum('payout') - $slips->sum('stake'), 2),
            ];
        }

        return $out;
    }
}
```

---

## 5️⃣ Thin HTTP Layer – `SlipResolutionController`

```php
<?php
// app/Http/Controllers/Api/SlipResolutionController.php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResolveSlipRequest;
use App\Models\MasterSlip;
use App\Services\SlipResolution\SlipResolutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class SlipResolutionController extends Controller
{
    public function __construct(
        private SlipResolutionService $resolutionService
    ) {}

    /**
     * POST /api/slips/resolve
     *
     * @param ResolveSlipRequest $request   (validated)
     * @return JsonResponse
     */
    public function resolveSlips(ResolveSlipRequest $request): JsonResponse
    {
        $masterSlipId = $request->validated()['master_slip_id'];
        $matchResults = $request->validated()['match_results'];

        /** @var MasterSlip $masterSlip */
        $masterSlip = MasterSlip::findOrFail($masterSlipId);

        try {
            $dto = $this->resolutionService->resolve($masterSlip, $matchResults);

            // Build the API response using data from the DTO
            return response()->json([
                'success' => true,
                'message' => 'Slip resolved successfully',
                'data'    => [
                    'master_slip' => [
                        'id'                => $masterSlip->id,
                        'name'              => $masterSlip->name,
                        'status'            => $masterSlip->resolution_state,
                        'resolved_at'       => $masterSlip->resolved_at,
                        'total_won'         => $dto->getResultDistribution()['won'],
                        'total_lost'        => $dto->getResultDistribution()['lost'],
                        'total_void'        => $dto->getResultDistribution()['void'],
                        'total_error'       => $dto->getResultDistribution()['error'],
                    ],
                    'resolution_summary' => [
                        'generated_slips'      => $dto->getTotalSlips(),
                        'historical_slips'     => count($dto->getHistoricalSlips()),
                        'result_distribution'  => $dto->getResultDistribution(),
                        'total_legs'           => $dto->getTotalLegs(),
                    ],
                ],
            ]);
        } catch (RuntimeException $e) {
            Log::error('[SLIP RESOLUTION CONTROLLER] Failed', [
                'master_slip_id' => $masterSlipId,
                'error'          => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // -----------------------------------------------------------------
    // The remaining three GET/DELETE endpoints are unchanged logic‑wise,
    // but they now use the newer services (HistoricalSlipWriter, etc.).
    // For brevity they are omitted – copy the old implementations and
    // replace direct Model calls with ResolutionStatsBuilder where
    // needed.
    // -----------------------------------------------------------------
}
```

### 5.1 Form Request – `ResolveSlipRequest`

```php
<?php
// app/Http/Requests/ResolveSlipRequest.php
declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ResolveSlipRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'master_slip_id'               => 'required|integer|exists:master_slips,id',
            'match_results'                => 'required|array',
            'match_results.*.home_goals'   => 'required|integer|min:0',
            'match_results.*.away_goals'   => 'required|integer|min:0',
            'match_results.*.halftime_home_goals' => 'nullable|integer|min:0',
            'match_results.*.halftime_away_goals' => 'nullable|integer|min:0',
        ];
    }
}
```

*The controller now receives a **validated** payload, no more manual validator calls.*

---

## 6️⃣ Model Adjustments (Eloquent)

### 6.1 `HistoricalSlip` – remove legacy JSON column (if it still exists)

```php
// database/migrations/2026_01_24_000001_remove_legacy_legs_from_historical_slips.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class RemoveLegacyLegsFromHistoricalSlips extends Migration
{
    public function up()
    {
        Schema::table('historical_slips', function (Blueprint $table) {
            $table->dropColumn('legacy_legs'); // column used by the old monolith
        });
    }

    public function down()
    {
        Schema::table('historical_slips', function (Blueprint $table) {
            $table->json('legacy_legs')->nullable();
        });
    }
}
```

### 6.2 Relationships

```php
// HistoricalSlip.php
public function legs()
{
    return $this->hasMany(LegPerformance::class);
}

// LegPerformance.php
public function historicalSlip()
{
    return $this->belongsTo(HistoricalSlip::class);
}

public function match()
{
    return $this->belongsTo(MatchModel::class, 'match_id');
}
```

Add the appropriate `$casts` for the JSON columns (`match_metadata`, `evaluation_data`, `comparison_data`).

```php
protected $casts = [
    'match_metadata'   => 'array',
    'evaluation_data'  => 'array',
    'comparison_data' => 'array',
];
```

---

## 7️⃣ Service‑Provider Binding

```php
<?php
// app/Providers/SlipResolutionServiceProvider.php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\SlipResolution\{
    SlipResolutionService,
    MatchResultUpdater,
    GeneratedSlipLoader,
    SlipResolver,
    LegEvaluator,
    PerformanceCalculator,
    HistoricalSlipWriter,
    LegPerformanceBatchWriter,
    ResolutionStatsBuilder
};

class SlipResolutionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Leaf services – no dependencies
        $this->app->singleton(LegEvaluator::class);
        $this->app->singleton(PerformanceCalculator::class);
        $this->app->singleton(MatchResultUpdater::class);
        $this->app->singleton(GeneratedSlipLoader::class);
        $this->app->singleton(HistoricalSlipWriter::class);
        $this->app->singleton(LegPerformanceBatchWriter::class);
        $this->app->singleton(ResolutionStatsBuilder::class);

        // SlipResolver depends on the two "engine" services
        $this->app->singleton(SlipResolver::class, function ($app) {
            return new SlipResolver(
                $app->make(LegEvaluator::class),
                $app->make(PerformanceCalculator::class)
            );
        });

        // Orchestrator – inject everything
        $this->app->singleton(SlipResolutionService::class, function ($app) {
            return new SlipResolutionService(
                $app->make(MatchResultUpdater::class),
                $app->make(GeneratedSlipLoader::class),
                $app->make(SlipResolver::class),
                $app->make(HistoricalSlipWriter::class),
                $app->make(LegPerformanceBatchWriter::class),
                $app->make(ResolutionStatsBuilder::class)
            );
        });
    }
}
```

Add the provider to `config/app.php` under `providers`.

---

## 8️⃣ Logging – Consistent Structure

All services use a **single tag** and a data payload array:

```php
Log::info('[SERVICE] Message', ['key' => $value, ...]);
Log::warning('[SERVICE] Something odd', [...]);
Log::error('[SERVICE] Fatal error', [...]);
```

You can later filter by `[SERVICE]` in your log viewer.  
If you need more granularity, pass a **context** string (`$serviceName`) into each method and include it in the message.

---

## 9️⃣ Testing Strategy

### Unit Tests (focus on a single class, mock everything else)

| Service | What to mock | Example assertions |
|---------|--------------|--------------------|
| `MatchResultUpdater` | `MatchModel::find` | Ensure `update` called with proper keys |
| `GeneratedSlipLoader` | `MasterSlip::generatedSlips()` | Verify `with(['legs.match'])` called |
| `LegEvaluator` | none (pure) | Input a leg + match result → expected outcome |
| `PerformanceCalculator` | none (pure) | Edge‑case odds, confidence, void outcomes |
| `HistoricalSlipWriter` | `HistoricalSlip::create` | Returns correct ID map |
| `LegPerformanceBatchWriter` | `LegPerformance::insert` | Called with batches of ≤100 |
| `SlipResolver` | mock `LegEvaluator`, `PerformanceCalculator` | Ensure slip‑level result follows loss‑early‑exit rule |
| `SlipResolutionService` | mock all leaf services | Whole flow commits & returns DTO; simulate a DB failure and verify rollback |

**Laravel test example (LegEvaluator)**

```php
public function test_match_result_home_win_is_won()
{
    $leg = new GeneratedSlipLeg([
        'market'    => 'match_result',
        'selection' => 'Home',
        'odds'      => 1.9,
    ]);

    $matchResults = [
        '101' => ['home_goals' => 2, 'away_goals' => 0],
    ];

    $evaluator = new LegEvaluator();
    $result = $evaluator->evaluate($leg, $matchResults);

    $this->assertSame('won', $result['outcome']);
    $this->assertSame('2-0', $result['actual_score']);
}
```

### Integration Tests

* Use an in‑memory SQLite DB (`php artisan config:clear` + env `DB_CONNECTION=sqlite`).  
* Seed a `master_slip` + a few `generated_slips` + legs + matches.  
* Call the controller endpoint (`$this->postJson('/api/slips/resolve', $payload)`).  
* Assert **transactionality** – after a forced exception, DB tables must be unchanged.

### End‑to‑End (Feature) Tests

* Run the whole HTTP request through the Laravel test client.  
* Verify JSON response shape matches the DTO.  
* Verify the created `historical_slips` & `leg_performances` rows exist.

---

## 10️⃣ Performance Improvements (already baked in)

| Improvement | Where it happens |
|-------------|-------------------|
| **Batch insert** (`LegPerformanceBatchWriter`) | Inserts 100 rows per query |
| **Eager loading** (`GeneratedSlipLoader`) | One query for slips + legs + matches |
| **Single transaction** (`SlipResolutionService`) | No partial state |
| **Early‑exit on loss** (`SlipResolver`) | Stops evaluating remaining legs |
| **DTO** – avoids repetitive model hydration | Service layer passes plain arrays |

If you ever hit a *very* large master slip (>10 k generated slips), wrap the whole resolution in a **queue job** (`dispatch(new ResolveSlipJob($masterSlipId, $matchResults))`). The job can reuse the same service classes – they’re already stateless.

---

## 11️⃣ Future Enhancements (quick‑look)

| Feature | What to add |
|---------|---------------|
| **Queue‑based background resolution** | Create a `ResolveSlipJob` that injects the same `SlipResolutionService`. |
| **Event broadcasting** | Fire `SlipResolved` after commit; listeners can push to analytics pipelines. |
| **Cache resolution stats** | Store the output of `ResolutionStatsBuilder` in Redis for 5 min TTL. |
| **Parallel sub‑resolution** | Split generated slips into chunks, dispatch a job per chunk, then combine results (requires deterministic IDs). |
| **Webhooks** | On job success, `Http::post($url, $payload)` to external partners. |

---

## 12️⃣ Quick Checklist – What to Do After Copy‑Paste

1. **Create the new directories & files** exactly as listed.  
2. **Add the DTO** (`ResolutionResult`).  
3. **Copy the service code** (all 9 services) and adjust namespaces if your app uses a different root.  
4. **Replace the controller** with the thin version above.  
5. **Add the FormRequest** (`ResolveSlipRequest`).  
6. **Add the migration** to drop `legacy_legs` (or rename it if you still need it).  
7. **Add the service provider** and register it.  
8. **Run `composer dump-autoload`** and `php artisan migrate`.  
9. **Run the unit‑/integration tests** to confirm everything works.  
10. **Optional:** add queue/job scaffolding, event listeners, caching.

---

### 🎉 You now have:

* **A clean, testable service layer** where every class does *one* thing.  
* **Immutable DTOs** that guarantee a contractual data shape.  
* **Explicit transaction handling** and **structured logging**.  
* **Eager‑load‑and‑batch‑write** for production‑grade performance.  

All the heavy lifting that previously lived inside `SlipResolutionController` has been extracted into purpose‑built services, making the system far easier to maintain, extend, and reason about. Happy coding! 🚀