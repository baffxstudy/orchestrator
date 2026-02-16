<?php

namespace App\Services\SlipResolution;

use App\Models\MasterSlip;
use App\Services\SlipResolution\DTO\ResolutionResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\HistoricalSlip;

/**
 * SlipResolutionService
 *
 * Orchestrator for resolution flow (resolve) and statistics retrieval (getResolutionStats).
 */
class SlipResolutionService
{
    protected MatchResultUpdater $matchUpdater;
    protected GeneratedSlipLoader $loader;
    protected SlipResolver $resolver;
    protected HistoricalSlipWriter $historicalWriter;
    protected ResolutionStatsBuilder $statsBuilder;
    protected LegPerformanceBatchWriter $legPerfBatchWriter;

    public function __construct(
        MatchResultUpdater $matchUpdater,
        GeneratedSlipLoader $loader,
        SlipResolver $resolver,
        HistoricalSlipWriter $historicalWriter,
        ResolutionStatsBuilder $statsBuilder,
        LegPerformanceBatchWriter $legPerfBatchWriter
    ) {
        $this->matchUpdater = $matchUpdater;
        $this->loader = $loader;
        $this->resolver = $resolver;
        $this->historicalWriter = $historicalWriter;
        $this->statsBuilder = $statsBuilder;
        $this->legPerfBatchWriter = $legPerfBatchWriter;
    }

    /**
     * Orchestrate full resolution for a master slip.
     *
     * @param int $masterSlipId
     * @param array $matchResults Associative array keyed by match id
     * @return ResolutionResult
     *
     * @throws \Exception
     */
    public function resolve(int $masterSlipId, array $matchResults): ResolutionResult
    {
        $masterSlip = MasterSlip::find($masterSlipId);
        if (!$masterSlip) {
            throw new \Exception('Master slip not found', 404);
        }

        $resolvedAt = Carbon::now();
        Log::info('[RESOLUTION START] Master slip resolution start', ['master_slip_id' => $masterSlipId]);

        // 1) Update matches
        $this->matchUpdater->updateBatch($matchResults);

        // 2) Load generated slips with legs
        $generatedSlips = $this->loader->loadForMasterSlip($masterSlipId);

        if ($generatedSlips->isEmpty()) {
            Log::warning('[NO GENERATED SLIPS] Nothing to resolve', ['master_slip_id' => $masterSlipId]);

            return new ResolutionResult(
                $masterSlipId,
                0,
                0,
                ['won' => 0, 'lost' => 0, 'void' => 0, 'error' => 0],
                collect(),
                []
            );
        }

        // 3) Resolve slips (pure computation)
        $resolvedPayloads = $this->resolver->resolveAll($generatedSlips, $matchResults, $resolvedAt);

        // 4) Persist historical slips and leg performances inside a transaction
        $createdHistorical = collect();
        $errors = [];

        DB::transaction(function () use (&$createdHistorical, &$errors, $resolvedPayloads, $masterSlip, $generatedSlips, $resolvedAt) {
            // 4a. Persist historical slips
            $createdHistorical = $this->historicalWriter->write($resolvedPayloads);

            // Build mapping: generated_slip_id => historical_slip_id
            $slipIdMap = [];
            foreach ($createdHistorical as $generatedSlipId => $historicalModel) {
                $slipIdMap[(int)$generatedSlipId] = (int)$historicalModel->id;
            }

            // 4b. Persist leg performances per resolved payload using batch writer
            foreach ($resolvedPayloads as $payload) {
                $generated = $payload['generated_slip'];
                $historical = $createdHistorical->get($generated->id) ?? null;

                if (!$historical) {
                    Log::warning('[HISTORICAL MISSING] Skipping leg writes', ['generated_slip_id' => $generated->id]);
                    continue;
                }

                $legRows = $payload['leg_performances'] ?? [];

                if (!empty($legRows)) {
                    // Attach a temporary generated_slip_id so writer can map FK; writer will attach historical_slip_id
                    $prepared = array_map(function ($row) use ($generated) {
                        $row['generated_slip_id'] = $generated->id;
                        return $row;
                    }, $legRows);

                    // Write batch (writer will resolve and normalize)
                    $this->legPerfBatchWriter->writeBatch($prepared, $slipIdMap);
                }

                // Update generated slip status
                $generated->status = 'resolved';
                $generated->result = $payload['historical']['result'] ?? 'void';
                $generated->resolved_at = $resolvedAt;
                $generated->resolution_state = 'resolved';
                $generated->save();
            }

            // 4c: Update master slip summary counters
            $masterSlip->total_won_slips = ($masterSlip->total_won_slips ?? 0) + $createdHistorical->filter(fn($h) => $h->result === 'won')->count();
            $masterSlip->total_lost_slips = ($masterSlip->total_lost_slips ?? 0) + $createdHistorical->filter(fn($h) => $h->result === 'lost')->count();
            $masterSlip->total_void_slips = ($masterSlip->total_void_slips ?? 0) + $createdHistorical->filter(fn($h) => $h->result === 'void')->count();
            $masterSlip->total_error_slips = ($masterSlip->total_error_slips ?? 0) + $createdHistorical->filter(fn($h) => $h->result === 'error')->count();
            $masterSlip->resolution_state = 'resolved';
            $masterSlip->resolved_at = $resolvedAt;
            $masterSlip->save();
        });

        // 5) Build distribution and DTO
        $resultDistribution = [
            'won' => $createdHistorical->filter(fn($h) => $h->result === 'won')->count(),
            'lost' => $createdHistorical->filter(fn($h) => $h->result === 'lost')->count(),
            'void' => $createdHistorical->filter(fn($h) => $h->result === 'void')->count(),
            'error' => $createdHistorical->filter(fn($h) => $h->result === 'error')->count(),
        ];

        $stats = $this->statsBuilder->build($createdHistorical);

        Log::info('[RESOLUTION COMPLETE]', ['master_slip_id' => $masterSlipId, 'summary' => $stats['summary'] ?? []]);

        return new ResolutionResult(
            $masterSlipId,
            $generatedSlips->count(),
            $createdHistorical->count(),
            $resultDistribution,
            $createdHistorical,
            $errors
        );
    }

    /**
     * Retrieve resolution statistics for a master slip with optional filters.
     *
     * (This method retains the earlier getResolutionStats behavior.)
     *
     * @param int $masterSlipId
     * @param array $filters
     * @return array
     */
    public function getResolutionStats(int $masterSlipId, array $filters = []): array
    {
        $masterSlip = MasterSlip::find($masterSlipId);
        if (!$masterSlip) {
            return ['error' => "Master slip not found", 'status' => 404];
        }

        $query = HistoricalSlip::where('master_slip_id', $masterSlipId);

        // Apply filters (date range, risk level, result, variation_type, performance range, market)
        if (!empty($filters['date_from'])) {
            $query->whereDate('settled_at', '>=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $query->whereDate('settled_at', '<=', $filters['date_to']);
        }
        if (!empty($filters['risk_level']) && in_array($filters['risk_level'], ['low','medium','high'], true)) {
            $query->where('risk_level', $filters['risk_level']);
        }
        if (!empty($filters['result']) && in_array($filters['result'], ['won','lost','void','error'], true)) {
            $query->where('result', $filters['result']);
        }
        if (!empty($filters['variation_type'])) {
            $query->where('variation_type', $filters['variation_type']);
        }
        if (isset($filters['min_performance'])) {
            $min = (float)$filters['min_performance'];
            if ($min <= 1.0) $min = $min * 100.0;
            $query->where('performance_score', '>=', $min);
        }
        if (isset($filters['max_performance'])) {
            $max = (float)$filters['max_performance'];
            if ($max <= 1.0) $max = $max * 100.0;
            $query->where('performance_score', '<=', $max);
        }
        if (!empty($filters['market'])) {
            $market = $filters['market'];
            $query->whereHas('legs', function ($q) use ($market) {
                $q->where('market', $market);
            });
        }

        $historicalSlips = $query->with('legs')->get();

        if ($historicalSlips->isEmpty()) {
            return ['error' => "No resolution data found for master slip {$masterSlipId}", 'status' => 404];
        }

        $summary = $this->statsBuilder->build($historicalSlips)['summary'] ?? [];

        $avgPerformance = $historicalSlips->avg('performance_score') ?? 0.0;
        $avgPerformanceNormalized = round($avgPerformance / 100.0, 2);

        // Market aggregation
        $marketAgg = [];
        foreach ($historicalSlips as $slip) {
            foreach ($slip->legs as $leg) {
                $key = ($leg->market ?? 'UNKNOWN') . '|' . ($leg->selection ?? 'UNKNOWN');
                if (!isset($marketAgg[$key])) {
                    $marketAgg[$key] = [
                        'market' => $leg->market ?? 'UNKNOWN',
                        'selection' => $leg->selection ?? 'UNKNOWN',
                        'total' => 0,
                        'won' => 0,
                    ];
                }
                $marketAgg[$key]['total'] += 1;
                if (($leg->result ?? '') === 'won') {
                    $marketAgg[$key]['won'] += 1;
                }
            }
        }

        $marketPerformance = array_values(array_map(function ($entry) {
            $entry['success_rate'] = $entry['total'] > 0
                ? round(($entry['won'] / $entry['total']) * 100, 2)
                : 0.0;
            return $entry;
        }, $marketAgg));

        usort($marketPerformance, function ($a, $b) {
            if ($b['success_rate'] === $a['success_rate']) {
                return $b['total'] <=> $a['total'];
            }
            return $b['success_rate'] <=> $a['success_rate'];
        });
        $marketPerformance = array_slice($marketPerformance, 0, 10);

        // Risk level breakdown
        $riskLevels = ['low','medium','high'];
        $riskPerformance = [];
        foreach ($riskLevels as $level) {
            $slips = $historicalSlips->where('risk_level', $level);
            if ($slips->isEmpty()) {
                $riskPerformance[$level] = null;
                continue;
            }
            $totalSlips = $slips->count();
            $wonSlips = $slips->where('result', 'won')->count();
            $avgPerf = round($slips->avg('performance_score') ?? 0.0, 2);
            $totalStaked = round($slips->sum('stake') ?? 0.0, 2);
            $totalPayout = round($slips->sum('payout') ?? 0.0, 2);
            $profit = round($totalPayout - $totalStaked, 2);

            $riskPerformance[$level] = [
                'total_slips' => $totalSlips,
                'won_slips' => $wonSlips,
                'win_rate' => $totalSlips > 0 ? round(($wonSlips / $totalSlips) * 100, 2) : 0.0,
                'average_performance_score' => $avgPerf / 100.0,
                'total_staked' => $totalStaked,
                'total_payout' => $totalPayout,
                'profit' => $profit,
            ];
        }

        $payload = [
            'summary' => [
                'total_slips' => $summary['total_slips'] ?? $historicalSlips->count(),
                'won_slips' => $summary['won_slips'] ?? $historicalSlips->where('result','won')->count(),
                'lost_slips' => $summary['lost_slips'] ?? $historicalSlips->where('result','lost')->count(),
                'void_slips' => $summary['void_slips'] ?? $historicalSlips->where('result','void')->count(),
                'error_slips' => $summary['error_slips'] ?? $historicalSlips->where('result','error')->count(),
                'win_rate' => $summary['win_rate'] ?? ($historicalSlips->count() ? round(($historicalSlips->where('result','won')->count() / $historicalSlips->count()) * 100, 2) : 0.0),
                'total_staked' => $summary['total_staked'] ?? round($historicalSlips->sum('stake'), 2),
                'total_payout' => $summary['total_payout'] ?? round($historicalSlips->sum('payout'), 2),
                'total_profit' => $summary['total_profit'] ?? round($historicalSlips->sum('payout') - $historicalSlips->sum('stake'), 2),
                'roi' => isset($summary['total_staked']) && $summary['total_staked'] > 0 ? round((($summary['total_payout'] - $summary['total_staked']) / $summary['total_staked']) * 100, 2) : 0.0,
            ],
            'market_performance' => $marketPerformance,
            'average_performance_score' => $avgPerformanceNormalized,
            'risk_level_performance' => $riskPerformance,
            'master_slip' => [
                'id' => $masterSlip->id,
                'name' => $masterSlip->name,
                'resolution_state' => $masterSlip->resolution_state,
                'resolved_at' => optional($masterSlip->resolved_at)->toIso8601String(),
            ],
            'filters_applied' => array_filter($filters, fn($v) => $v !== null && $v !== ''),
        ];

        return $payload;
    }
}