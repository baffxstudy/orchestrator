<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

use App\Services\ML\DatasetQueryService;
use App\Services\ML\MLTrainingClient;
use App\Services\ML\SlipAggregationService;
use App\Services\ML\TrainingRowBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates the Laravel → Python ML training handoff.
 *
 * Responsibilities: accept the request, call services in order,
 * forward the result.  No business rules live here.  If this file
 * grows beyond ~100 lines, logic is leaking from a service layer.
 */
class MLTrainingController extends Controller
{
    /** Sane upper bound for leg-count filter (matches engine MAX_LEGS). */
    private const MAX_LEGS_DEFAULT = 50;

    public function __construct(
        private readonly DatasetQueryService    $queryService,
        private readonly SlipAggregationService $aggregationService,
        private readonly TrainingRowBuilder     $rowBuilder,
        private readonly MLTrainingClient       $mlClient,
    ) {}

    /**
     * POST /api/ml/train
     *
     * Flow:
     *   1. Extract filters from the request
     *   2. Fetch eligible historical slips
     *   3. Aggregate leg data into slip-level features
     *   4. Build canonical training rows
     *   5. Version the dataset
     *   6. POST the payload to Python /train
     *   7. Return Python's response + local metadata
     *
     * MLTrainingClient::sendTrainingData() throws on any non-2xx
     * from Python, so step 6 failures land in the catch block
     * below — no separate error check needed.
     */
    public function train(Request $request): JsonResponse
    {
        Log::info('[ML TRAINING] Starting training dataset generation', [
            'filters' => $request->all(),
        ]);

        try {
            // 1. filters
            $filters = $this->extractFilters($request);

            // 2. query
            $historicalSlips = $this->queryService->fetchEligibleSlips($filters);

            if ($historicalSlips->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No eligible slips found for training',
                    'filters' => $filters,
                ], 404);
            }

            Log::info('[ML TRAINING] Eligible slips found', [
                'slip_count'      => $historicalSlips->count(),
                'filters_applied' => $filters,
            ]);

            // 3. aggregate
            $aggregatedSlips = $this->aggregationService->aggregateSlips($historicalSlips);

            // 4. build rows
            $trainingRows = $this->rowBuilder->buildRows($aggregatedSlips);

            // 5. version
            $datasetVersion = $this->generateDatasetVersion($filters);
            $generatedAt    = now()->toISOString();

            // 6. send  (throws on Python error — caught below)
            $payload = [
                'dataset_version' => $datasetVersion,
                'generated_at'    => $generatedAt,
                'slips'           => $trainingRows,
            ];

            $mlResponse = $this->mlClient->sendTrainingData($payload);

            // 7. return
            return response()->json([
                'success'             => true,
                'message'             => 'Training dataset generated and sent to ML service',
                'dataset_metadata'    => [
                    'version'      => $datasetVersion,
                    'generated_at' => $generatedAt,
                    'slip_count'   => count($trainingRows),
                    'filters'      => $filters,
                ],
                'ml_service_response' => $mlResponse,
            ]);

        } catch (\Exception $e) {
            Log::error('[ML TRAINING] Dataset generation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success'       => false,
                'message'       => 'Failed to generate training dataset: ' . $e->getMessage(),
                'error_details' => config('app.debug') ? $e->getTraceAsString() : null,
            ], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Pull recognised filter keys from the request.  Everything is
     * typed here so downstream services receive clean values.
     */
    private function extractFilters(Request $request): array
    {
        return [
            'start_date'         => $request->get('start_date'),
            'end_date'           => $request->get('end_date'),
            'min_slip_count'     => (int)  $request->get('min_slip_count', 1),
            'exclude_void_slips' => (bool) $request->get('exclude_void_slips', false),
            'strategy'           => $request->get('strategy'),
            'risk_level'         => $request->get('risk_level'),
            'min_legs'           => (int)  $request->get('min_legs', 1),
            'max_legs'           => (int)  $request->get('max_legs', self::MAX_LEGS_DEFAULT),
        ];
    }

    /**
     * Deterministic version string: timestamp + hash of the filters.
     * Same filters at the same minute → same version.  Useful for
     * cache-style deduplication on the Laravel side.
     */
    private function generateDatasetVersion(array $filters): string
    {
        $filterHash = md5(serialize($filters));
        $timestamp  = now()->format('Y-m-d_H-i');

        return "{$timestamp}_{$filterHash}";
    }
}