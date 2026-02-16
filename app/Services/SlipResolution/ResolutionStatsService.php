<?php

declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\MasterSlip;
use App\Models\HistoricalSlip;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Resolution Statistics Service
 *
 * Gathers and calculates comprehensive statistics for resolved slips
 * with support for advanced filtering and performance analysis.
 */
final class ResolutionStatsService
{
    /**
     * Gather resolution statistics for a master slip with optional filters.
     *
     * @param int $masterSlipId Master slip identifier
     * @param array<string, mixed> $filters Optional filters
     *
     * @return array<string, mixed> Complete statistics payload
     *
     * @throws ModelNotFoundException If master slip or data not found
     */
    public function gather(int $masterSlipId, array $filters = []): array
    {
        // Load master slip
        $masterSlip = MasterSlip::findOrFail($masterSlipId);

        // Build filtered query
        $historicalSlips = $this->buildFilteredQuery($masterSlipId, $filters)->get();

        // Validate data exists
        if ($historicalSlips->isEmpty()) {
            throw new ModelNotFoundException(
                "No resolution data found for master slip {$masterSlipId}"
            );
        }

        Log::info('[RESOLUTION STATS] Gathering statistics', [
            'master_slip_id' => $masterSlipId,
            'total_slips' => $historicalSlips->count(),
            'filters_count' => count(array_filter($filters)),
        ]);

        // Calculate statistics
        $stats = $this->calculateResolutionStats($historicalSlips);

        // Attach master slip metadata
        $stats['master_slip'] = [
            'id' => $masterSlip->id,
            'name' => $masterSlip->name,
            'resolution_state' => $masterSlip->resolution_state,
            'resolved_at' => $masterSlip->resolved_at,
        ];

        // Attach applied filters
        $stats['filters_applied'] = $this->getAppliedFilters($filters);

        return $stats;
    }

    /**
     * Build filtered query for historical slips.
     */
    private function buildFilteredQuery(int $masterSlipId, array $filters)
    {
        $query = HistoricalSlip::where('master_slip_id', $masterSlipId);

        // Date range
        if (!empty($filters['date_from'])) {
            $query->where('settled_at', '>=', $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $query->where('settled_at', '<=', $filters['date_to']);
        }

        // Risk level
        if (!empty($filters['risk_level'])) {
            $query->where('risk_level', $filters['risk_level']);
        }

        // Result
        if (!empty($filters['result'])) {
            $query->where('result', $filters['result']);
        }

        // Performance score range
        if (isset($filters['min_performance'])) {
            $query->where('performance_score', '>=', (float) $filters['min_performance']);
        }

        if (isset($filters['max_performance'])) {
            $query->where('performance_score', '<=', (float) $filters['max_performance']);
        }

        // Variation type
        if (!empty($filters['variation_type'])) {
            $query->where('variation_type', $filters['variation_type']);
        }

        $query->orderBy('settled_at', 'desc');

        return $query;
    }

    /**
     * Calculate comprehensive resolution statistics.
     */
    private function calculateResolutionStats(Collection $historicalSlips): array
    {
        $totalSlips = $historicalSlips->count();
        $wonSlips = $historicalSlips->where('result', 'won')->count();
        $lostSlips = $historicalSlips->where('result', 'lost')->count();
        $voidSlips = $historicalSlips->where('result', 'void')->count();
        $errorSlips = $historicalSlips->where('result', 'error')->count();

        $totalStaked = $historicalSlips->sum('stake');
        $totalPayout = $historicalSlips->sum('payout');
        $totalProfit = $totalPayout - $totalStaked;

        return [
            'summary' => [
                'total_slips' => $totalSlips,
                'won_slips' => $wonSlips,
                'lost_slips' => $lostSlips,
                'void_slips' => $voidSlips,
                'error_slips' => $errorSlips,
                'win_rate' => $totalSlips > 0 ? round(($wonSlips / $totalSlips) * 100, 2) : 0,
                'total_staked' => round($totalStaked, 2),
                'total_payout' => round($totalPayout, 2),
                'total_profit' => round($totalProfit, 2),
                'roi' => $totalStaked > 0 ? round(($totalProfit / $totalStaked) * 100, 2) : 0,
            ],
            'market_performance' => $this->calculateMarketPerformance($historicalSlips),
            'average_performance_score' => round($historicalSlips->avg('performance_score') ?? 0, 2),
            'risk_level_performance' => $this->calculateRiskPerformance($historicalSlips),
        ];
    }

    /**
     * Calculate performance by risk level.
     */
    private function calculateRiskPerformance(Collection $historicalSlips): array
    {
        $riskLevels = ['low', 'medium', 'high'];
        $performance = [];

        foreach ($riskLevels as $risk) {
            $slips = $historicalSlips->where('risk_level', $risk);

            if ($slips->isEmpty()) {
                $performance[$risk] = null;
                continue;
            }

            $staked = $slips->sum('stake');
            $payout = $slips->sum('payout');

            $performance[$risk] = [
                'total_slips' => $slips->count(),
                'won_slips' => $slips->where('result', 'won')->count(),
                'win_rate' => round(($slips->where('result', 'won')->count() / $slips->count()) * 100, 2),
                'average_performance_score' => round($slips->avg('performance_score') ?? 0, 2),
                'total_staked' => round($staked, 2),
                'total_payout' => round($payout, 2),
                'profit' => round($payout - $staked, 2),
            ];
        }

        return $performance;
    }

    /**
     * Calculate market performance from market_analysis JSON.
     */
    private function calculateMarketPerformance(Collection $historicalSlips): array
    {
        $marketPerformance = [];

        foreach ($historicalSlips as $slip) {
            $analysis = is_string($slip->market_analysis)
                ? json_decode($slip->market_analysis, true)
                : ($slip->market_analysis ?? []);

            if (!is_array($analysis)) {
                continue;
            }

            foreach ($analysis as $market) {
                if (!isset($market['market'], $market['selection'])) {
                    continue;
                }

                $key = $market['market'] . '|' . $market['selection'];

                if (!isset($marketPerformance[$key])) {
                    $marketPerformance[$key] = [
                        'market' => $market['market'],
                        'selection' => $market['selection'],
                        'total' => 0,
                        'won' => 0,
                    ];
                }

                $marketPerformance[$key]['total'] += $market['total_occurrences'] ?? 1;
                $marketPerformance[$key]['won'] += $market['won_occurrences'] ?? 0;
            }
        }

        foreach ($marketPerformance as &$market) {
            $market['success_rate'] = $market['total'] > 0
                ? round(($market['won'] / $market['total']) * 100, 2)
                : 0;
        }

        usort($marketPerformance, fn($a, $b) => $b['success_rate'] <=> $a['success_rate']);

        return array_slice($marketPerformance, 0, 10);
    }

    /**
     * Get applied filters for response.
     */
    private function getAppliedFilters(array $filters): array
    {
        return array_filter([
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
            'risk_level' => $filters['risk_level'] ?? null,
            'result' => $filters['result'] ?? null,
            'min_performance' => $filters['min_performance'] ?? null,
            'max_performance' => $filters['max_performance'] ?? null,
            'variation_type' => $filters['variation_type'] ?? null,
        ], fn($value) => $value !== null);
    }
}


