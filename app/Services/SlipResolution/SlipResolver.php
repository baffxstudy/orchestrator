<?php

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlip;
use App\Models\GeneratedSlipLeg;
use App\Services\SlipResolution\DTO\ResolutionResult;
use App\Services\SlipResolution\PerformanceCalculator;
use App\Services\SlipResolution\LegEvaluator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class SlipResolver
{
    protected LegEvaluator $evaluator;
    protected PerformanceCalculator $performanceCalculator;

    public function __construct(LegEvaluator $evaluator, PerformanceCalculator $performanceCalculator)
    {
        $this->evaluator = $evaluator;
        $this->performanceCalculator = $performanceCalculator;
    }

    /**
     * Resolve a collection of generated slips. Returns an array of resolved slip payloads:
     * [
     *   [
     *     'generated_slip' => GeneratedSlip,
     *     'historical' => [ 'slip_row_attributes' => ... ],
     *     'leg_performances' => [ [ ... ], ... ]
     *   ],
     *   ...
     * ]
     *
     * Does not persist historical / leg_performance rows — writers will handle persistence inside a transaction.
     */
    public function resolveAll(Collection $generatedSlips, array $matchResults, Carbon $resolvedAt): array
    {
        $results = [];

        foreach ($generatedSlips as $generatedSlip) {
            try {
                $result = $this->resolveSingle($generatedSlip, $matchResults, $resolvedAt);
                if ($result) {
                    $results[] = $result;
                }
            } catch (\Throwable $e) {
                Log::error('[SLIP RESOLVE ERROR]', [
                    'generated_slip_id' => $generatedSlip->id,
                    'error' => $e->getMessage()
                ]);
                // create an error record payload so writer may persist a voided historical slip
                $results[] = $this->buildErrorSlipPayload($generatedSlip, $e->getMessage(), $resolvedAt);
            }
        }

        return $results;
    }

    private function resolveSingle(GeneratedSlip $generatedSlip, array $matchResults, Carbon $resolvedAt): ?array
    {
        $legs = $generatedSlip->legs;
        if ($legs->isEmpty()) {
            return $this->buildErrorSlipPayload($generatedSlip, 'No legs present', $resolvedAt);
        }

        $hasVoid = false;
        $slipResult = 'won';
        $legPerformances = [];

        foreach ($legs as $index => $leg) {
            $evaluation = $this->evaluator->evaluate($leg, $matchResults);

            // Build leg performance row (not persisted yet)
            $legPerf = $this->performanceCalculator->buildLegPerformanceRow(
                $generatedSlip,
                $leg,
                $evaluation,
                $index,
                $matchResults,
                $resolvedAt
            );

            $legPerformances[] = $legPerf;

            if ($evaluation['outcome'] === 'lost') {
                $slipResult = 'lost';
                break;
            }

            if (in_array($evaluation['outcome'], ['void', 'pending'])) {
                $hasVoid = true;
            }
        }

        if ($slipResult === 'won' && $hasVoid) {
            $slipResult = 'void';
        }

        $payout = ($slipResult === 'won') ? ($generatedSlip->stake * (float)$generatedSlip->total_odds) : 0.0;

        $performanceScore = $this->performanceCalculator->calculateSlipScore(
            (float) ($generatedSlip->confidence_score ?? 0.5),
            $generatedSlip->risk_level ?? 'medium',
            $slipResult,
            (float) $payout,
            (float) $generatedSlip->stake
        );

        // Build historical slip attributes (array) — writer will persist
        $historicalAttrs = [
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id' => $generatedSlip->slip_id,
            'total_odds' => (float) $generatedSlip->total_odds,
            'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level' => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake' => (float) $generatedSlip->stake,
            'result' => $slipResult,
            'payout' => (float) $payout,
            'performance_score' => (float) $performanceScore,
            'settled_at' => $resolvedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return [
            'generated_slip' => $generatedSlip,
            'historical' => $historicalAttrs,
            'leg_performances' => $legPerformances,
            'resolved_at' => $resolvedAt,
        ];
    }

    private function buildErrorSlipPayload(GeneratedSlip $generatedSlip, string $errorMessage, Carbon $resolvedAt): array
    {
        $historicalAttrs = [
            'master_slip_id' => $generatedSlip->master_slip_id,
            'slip_id' => $generatedSlip->slip_id,
            'total_odds' => (float) $generatedSlip->total_odds,
            'confidence_score' => (float) ($generatedSlip->confidence_score ?? 0.5),
            'risk_level' => $generatedSlip->risk_level ?? 'medium',
            'variation_type' => $generatedSlip->variation_type ?? 'core',
            'stake' => (float) $generatedSlip->stake,
            'result' => 'void',
            'payout' => 0.0,
            'performance_score' => 0.0,
            'error_message' => $errorMessage,
            'settled_at' => $resolvedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return [
            'generated_slip' => $generatedSlip,
            'historical' => $historicalAttrs,
            'leg_performances' => [],
            'resolved_at' => $resolvedAt,
        ];
    }
}