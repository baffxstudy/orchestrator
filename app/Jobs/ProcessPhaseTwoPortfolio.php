<?php
// app/Jobs/ProcessPhaseTwoPortfolio.php

namespace App\Jobs;

use App\Models\MasterSlip;
use App\Models\OptimizedSlip;
use App\Models\OptimizedSlipLeg;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessPhaseTwoPortfolio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120; // 2 minutes timeout
    public $tries = 3; // Retry 3 times
    public $backoff = [30, 60, 120]; // Wait 30s, 60s, 120s between retries

    protected $masterSlipId;
    protected $portfolioData;

    public function __construct($masterSlipId, $portfolioData)
    {
        $this->masterSlipId = $masterSlipId;
        $this->portfolioData = $portfolioData;

        // Log job creation
        Log::info('PHASE 2 JOB: Job created', [
            'master_slip_id' => $masterSlipId,
            'slip_count' => count($portfolioData['final_slips'] ?? []),
            'job_id' => $this->job->getJobId() ?? 'unknown'
        ]);
    }

    public function handle()
    {
        Log::info('PHASE 2 JOB: Starting processing', [
            'master_slip_id' => $this->masterSlipId,
            'attempt' => $this->attempts(),
            'job_id' => $this->job->getJobId() ?? 'unknown'
        ]);

        $masterSlip = MasterSlip::find($this->masterSlipId);

        if (!$masterSlip) {
            Log::error('PHASE 2 JOB: Master slip not found', ['id' => $this->masterSlipId]);
            $this->fail(new \Exception("Master slip {$this->masterSlipId} not found"));
            return;
        }

        DB::beginTransaction();

        try {
            Log::info('PHASE 2 JOB: Deleting existing optimized slips', [
                'master_slip_id' => $this->masterSlipId
            ]);

            // Delete existing optimized slips and their legs
            $deletedSlips = OptimizedSlip::where('master_slip_id', $this->masterSlipId)->delete();
            Log::info('PHASE 2 JOB: Deleted existing slips', ['count' => $deletedSlips]);

            $processedCount = 0;
            $savedSlipIds = [];
            $totalStake = 0;
            $totalPossibleReturn = 0;
            $riskDistribution = ['low' => 0, 'medium' => 0, 'high' => 0, 'mixed' => 0];

            Log::info('PHASE 2 JOB: Processing final slips', [
                'slip_count' => count($this->portfolioData['final_slips'] ?? [])
            ]);

            foreach ($this->portfolioData['final_slips'] as $index => $slipData) {
                Log::debug('PHASE 2 JOB: Processing slip', [
                    'index' => $index,
                    'slip_id' => $slipData['slip_id'] ?? 'unknown'
                ]);

                // Validate required fields
                $requiredFields = [
                    'slip_id',
                    'legs',
                    'total_odds',
                    'confidence_score',
                    'stake',
                    'risk_category',
                    'coverage_role',
                    'original_risk_level'
                ];

                foreach ($requiredFields as $field) {
                    if (!isset($slipData[$field])) {
                        throw new \Exception("Missing required field: {$field} in slip index {$index}");
                    }
                }

                // NORMALIZE DATA - This is crucial!
                $normalizedData = $this->normalizeSlipData($slipData);

                // Create the optimized slip
                $optimizedSlip = OptimizedSlip::create([
                    'master_slip_id' => $this->masterSlipId,
                    'slip_id' => $normalizedData['slip_id'],
                    'total_odds' => $normalizedData['total_odds'],
                    'confidence_score' => $normalizedData['confidence_score'],
                    'stake' => $normalizedData['stake'],
                    'risk_category' => $normalizedData['risk_category'],
                    'diversity_score' => $normalizedData['diversity_score'],
                    'coverage_role' => $normalizedData['coverage_role'],
                    'original_risk_level' => $normalizedData['original_risk_level'],
                    'true_risk_score' => $normalizedData['true_risk_score'],
                    'possible_return' => $normalizedData['possible_return'],
                    'metadata' => $normalizedData['metadata']
                ]);

                $totalStake += $normalizedData['stake'];
                $totalPossibleReturn += $normalizedData['possible_return'];
                $riskDistribution[$normalizedData['risk_category']]++;

                Log::debug('PHASE 2 JOB: Created slip', [
                    'db_id' => $optimizedSlip->id,
                    'slip_id' => $optimizedSlip->slip_id,
                    'stake' => $normalizedData['stake']
                ]);

                // Create legs
                $legsCreated = 0;
                foreach ($slipData['legs'] as $legIndex => $legData) {
                    OptimizedSlipLeg::create([
                        'optimized_slip_id' => $optimizedSlip->id,
                        'match_id' => $legData['match_id'] ?? 'unknown',
                        'market' => $legData['market'] ?? 'unknown',
                        'selection' => $legData['selection'] ?? 'unknown',
                        'odds' => $legData['odds'] ?? 1.0,
                        'is_fallback' => str_contains($optimizedSlip->slip_id, 'PLACEHOLDER') ||
                            str_contains($optimizedSlip->slip_id, 'FALLBACK')
                    ]);
                    $legsCreated++;
                }

                Log::debug('PHASE 2 JOB: Created legs', [
                    'slip_id' => $optimizedSlip->slip_id,
                    'legs_count' => $legsCreated
                ]);

                $savedSlipIds[] = $optimizedSlip->slip_id;
                $processedCount++;
            }

            Log::info('PHASE 2 JOB: Portfolio processed', [
                'slips_processed' => $processedCount,
                'total_stake' => $totalStake,
                'total_possible_return' => $totalPossibleReturn,
                'risk_distribution' => $riskDistribution
            ]);

            // Calculate metrics
            $metrics = $this->calculateMetrics($processedCount, $totalStake, $totalPossibleReturn, $riskDistribution);

            // Update master slip
            $masterSlip->update([
                'phase_two_status' => 'completed',
                'phase_two_completed_at' => now(),
                'phase_two_error' => null,
                'bankroll' => $totalStake,
                'coverage_score' => $this->portfolioData['metrics']['coverage_score'] ?? 0,
                'phase_two_metrics' => array_merge($metrics, [
                    'engine' => $this->portfolioData['engine'] ?? 'unknown',
                    'engine_version' => $this->portfolioData['engine_version'] ?? 'unknown',
                    'portfolio_id' => $this->portfolioData['portfolio_id'] ?? null,
                    'risk_distribution' => $riskDistribution,
                    'total_processed_slips' => $processedCount,
                    'saved_slip_ids' => $savedSlipIds,
                    'processing_time' => now()->toISOString(),
                    'job_id' => $this->job->getJobId()
                ])
            ]);

            DB::commit();

            Log::info('PHASE 2 JOB: Successfully completed', [
                'master_slip_id' => $this->masterSlipId,
                'slips_saved' => $processedCount,
                'total_stake' => $totalStake,
                'risk_distribution' => $riskDistribution
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('PHASE 2 JOB: Processing failed', [
                'master_slip_id' => $this->masterSlipId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            // Update master slip with error
            $masterSlip->update([
                'phase_two_status' => 'processing_failed',
                'phase_two_failed_at' => now(),
                'phase_two_error' => substr($e->getMessage(), 0, 500)
            ]);

            // Re-throw for job retry
            throw $e;
        }
    }

    /**
     * Normalize slip data - handle Python/Laravel data type mismatches
     */
    private function normalizeSlipData(array $slipData): array
    {
        // Force numeric conversion
        $totalOdds = floatval($slipData['total_odds']);
        $confidence = floatval($slipData['confidence_score']);
        $stake = floatval($slipData['stake']);
        $trueRiskScore = floatval($slipData['true_risk_score'] ?? 0.5);
        $diversityScore = floatval($slipData['diversity_score'] ?? 0);

        // Calculate possible return
        $possibleReturn = $stake * $totalOdds;

        // Normalize risk category
        $riskCategory = strtolower(trim($slipData['risk_category']));
        $validCategories = ['low', 'medium', 'high', 'mixed'];
        if (!in_array($riskCategory, $validCategories)) {
            $riskCategory = 'medium'; // Default fallback
        }

        // Normalize coverage role
        $coverageRole = strtolower(trim($slipData['coverage_role']));
        $validRoles = ['core', 'hedge', 'upside', 'balancer'];
        if (!in_array($coverageRole, $validRoles)) {
            $coverageRole = 'core'; // Default fallback
        }

        return [
            'slip_id' => strval($slipData['slip_id']),
            'total_odds' => $totalOdds,
            'confidence_score' => $confidence,
            'stake' => $stake,
            'risk_category' => $riskCategory,
            'true_risk_score' => $trueRiskScore,
            'diversity_score' => $diversityScore,
            'coverage_role' => $coverageRole,
            'original_risk_level' => strval($slipData['original_risk_level'] ?? 'medium'),
            'possible_return' => $possibleReturn,
            'metadata' => [
                'legs_count' => count($slipData['legs'] ?? []),
                'normalized_at' => now()->toISOString(),
                'original_data_sample' => [
                    'slip_id' => $slipData['slip_id'],
                    'total_odds' => $slipData['total_odds']
                ]
            ]
        ];
    }

    /**
     * Calculate portfolio metrics
     */
    private function calculateMetrics($slipCount, $totalStake, $totalPossibleReturn, $riskDistribution): array
    {
        $avgOdds = $totalPossibleReturn / max($totalStake, 1);
        $avgStake = $totalStake / max($slipCount, 1);

        $riskPercentage = [];
        foreach ($riskDistribution as $risk => $count) {
            $riskPercentage[$risk] = ($count / max($slipCount, 1)) * 100;
        }

        return [
            'total_slips' => $slipCount,
            'total_stake' => $totalStake,
            'total_possible_return' => $totalPossibleReturn,
            'average_odds' => round($avgOdds, 2),
            'average_stake' => round($avgStake, 2),
            'risk_distribution' => $riskDistribution,
            'risk_percentage' => $riskPercentage,
            'calculated_at' => now()->toISOString()
        ];
    }

    /**
     * Handle job failure
     */
    public function failed(\Throwable $exception)
    {
        Log::critical('PHASE 2 JOB: Job failed permanently', [
            'master_slip_id' => $this->masterSlipId,
            'error' => $exception->getMessage(),
            'job_id' => $this->job->getJobId(),
            'attempts' => $this->attempts()
        ]);

        // Update master slip with permanent failure
        $masterSlip = MasterSlip::find($this->masterSlipId);
        if ($masterSlip) {
            $masterSlip->update([
                'phase_two_status' => 'job_failed',
                'phase_two_failed_at' => now(),
                'phase_two_error' => "Job failed after {$this->attempts()} attempts: " .
                    substr($exception->getMessage(), 0, 500)
            ]);
        }
    }
}