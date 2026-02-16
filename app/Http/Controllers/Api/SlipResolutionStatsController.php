<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SlipResolution\SlipResolutionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SlipResolutionStatsController extends Controller
{
    protected SlipResolutionService $service;

    public function __construct(SlipResolutionService $service)
    {
        $this->service = $service;
    }

    /**
     * GET /api/master-slips/{masterSlipId}/resolution-stats
     *
     * Accepts optional query params:
     * - date_from, date_to (YYYY-MM-DD)
     * - risk_level (low|medium|high)
     * - result (won|lost|void|error)
     * - min_performance, max_performance (numeric, if <=1 treated as 0-1 and scaled to 0-100)
     * - variation_type
     * - market
     */
    public function getResolutionStats(Request $request, int $masterSlipId): JsonResponse
    {
        $filters = $request->only([
            'date_from',
            'date_to',
            'risk_level',
            'result',
            'min_performance',
            'max_performance',
            'variation_type',
            'market',
        ]);

        try {
            $result = $this->service->getResolutionStats($masterSlipId, $filters);

            if (isset($result['error'])) {
                return response()->json([
                    'success' => false,
                    'message' => $result['error']
                ], $result['status'] ?? 404);
            }

            return response()->json([
                'success' => true,
                'data' => $result
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('[GET RESOLUTION STATS ERROR]', [
                'master_slip_id' => $masterSlipId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to get resolution statistics'
            ], 500);
        }
    }
}