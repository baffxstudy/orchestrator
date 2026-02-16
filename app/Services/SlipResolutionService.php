<?php

namespace App\Services;

use App\Models\MasterSlip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\SlipResolution\MatchResultUpdater;
use App\Services\SlipResolution\SlipResolver;
use App\Services\SlipResolution\LegPerformanceBatchWriter;
use App\Services\SlipResolution\HistoricalSlipWriter;
use App\Services\SlipResolution\ResolutionStatsBuilder;
use App\Services\SlipResolution\GeneratedSlipLoader;

class SlipResolutionService
{
 /**
     * ✅ PHASE 2: MAIN ORCHESTRATOR SERVICE
     * Coordinates the entire slip resolution flow without doing detailed work
     * Follows Single Responsibility Principle - orchestrates, doesn't implement
     */

    public function __construct(
        private MatchResultUpdater $matchUpdater,
        private GeneratedSlipLoader $slipLoader,
        private SlipResolver $resolver,
        private LegPerformanceBatchWriter $legWriter,
        private HistoricalSlipWriter $slipWriter,
        private ResolutionStatsBuilder $statsBuilder
    ) {
        // All collaborators injected automatically via Laravel container
    }

    
    /**
     * ✅ MAIN RESOLUTION ENTRY POINT
     * Called by controller after validation and authorization
     * Orchestrates the complete resolution pipeline
     * 
     * @param MasterSlip $masterSlip The master slip to resolve
     * @param array $matchResults Array of match results [match_id => [home_goals, away_goals, ...]]
     * @param Carbon $resolvedAt When the resolution occurred
     * @return array Resolution summary for API response
     * @throws \Exception If resolution fails (transaction rolls back)
     */
    public function resolve(MasterSlip $masterSlip, array $matchResults, Carbon $resolvedAt): array
    {
        Log::info('[ORCHESTRATOR START] Beginning slip resolution flow', [
            'master_slip_id' => $masterSlip->id,
            'match_count' => count($matchResults),
            'orchestrator_class' => __CLASS__
        ]);

        try {
            // ✅ STEP 1: Update match results in database
            $this->matchUpdater->update($matchResults);
            
            Log::debug('[ORCHESTRATOR] Match results updated', [
                'updated_matches' => count($matchResults)
            ]);

            // ✅ STEP 2: Load all generated slips with their legs
            $generatedSlips = $this->slipLoader->load($masterSlip);
            
            Log::debug('[ORCHESTRATOR] Generated slips loaded', [
                'slip_count' => $generatedSlips->count()
            ]);

            // ✅ STEP 3: Resolve all slips (in-memory evaluation)
            $resolutionResult = $this->resolver->resolveAll($generatedSlips, $matchResults, $resolvedAt);
            
            Log::debug('[ORCHESTRATOR] Slips resolved in memory', [
                'resolved_count' => $resolutionResult->getResolvedSlipCount(),
                'leg_count' => $resolutionResult->getTotalLegCount()
            ]);

            // ✅ STEP 4: Execute database writes in single transaction
            // This ensures data consistency - either all writes succeed or none do
            $writeResult = DB::transaction(function () use ($resolutionResult, $resolvedAt) {
                // Write historical slips first (parent records)
                $writtenSlips = $this->slipWriter->write($resolutionResult->getHistoricalSlips(), $resolvedAt);
                
                // Batch write leg performances (child records)
                $writtenLegs = $this->legWriter->flush($resolutionResult->getLegPerformances());
                
                return [
                    'slips_written' => $writtenSlips,
                    'legs_written' => $writtenLegs
                ];
            });
            
            Log::debug('[ORCHESTRATOR] Database writes completed', $writeResult);

            // ✅ STEP 5: Update master slip status
            $this->updateMasterSlipStatus($masterSlip, $resolutionResult, $resolvedAt);
            
            Log::debug('[ORCHESTRATOR] Master slip updated', [
                'master_slip_id' => $masterSlip->id,
                'status' => 'resolved'
            ]);

            // ✅ STEP 6: Build and return summary statistics
            $summary = $this->statsBuilder->build($resolutionResult);
            
            Log::info('[ORCHESTRATOR COMPLETE] Resolution flow finished successfully', [
                'master_slip_id' => $masterSlip->id,
                'summary_keys' => array_keys($summary)
            ]);

            return $summary;

        } catch (\Exception $e) {
            // ✅ CRITICAL: Transaction automatically rolls back on exception
            Log::error('[ORCHESTRATOR FAILED] Resolution flow aborted', [
                'master_slip_id' => $masterSlip->id,
                'error' => $e->getMessage(),
                'exception_class' => get_class($e),
                'orchestrator_step' => $this->identifyFailedStep($e)
            ]);
            
            // Re-throw for controller to handle with proper HTTP response
            throw new \RuntimeException(
                "Slip resolution failed for master slip #{$masterSlip->id}: " . $e->getMessage(),
                0,
                $e
            );
        }
    }

        /**
     * ✅ HELPER: Update master slip with resolution results
     * This is the only direct model operation in the orchestrator
     * Could be extracted to a separate service if needed later
     * 
     * @param MasterSlip $masterSlip
     * @param mixed $resolutionResult From SlipResolver
     * @param Carbon $resolvedAt
     */
    private function updateMasterSlipStatus(MasterSlip $masterSlip, $resolutionResult, Carbon $resolvedAt): void
    {
        $distribution = $resolutionResult->getResultDistribution();
        
        $masterSlip->update([
            'resolution_state' => 'resolved',
            'resolved_at' => $resolvedAt,
            'updated_at' => now(),
            'total_won_slips' => $distribution['won'] ?? 0,
            'total_lost_slips' => $distribution['lost'] ?? 0,
            'total_void_slips' => $distribution['void'] ?? 0,
            'total_error_slips' => $distribution['error'] ?? 0
        ]);
        
        Log::debug('[MASTER SLIP UPDATED] Status synchronized', [
            'master_slip_id' => $masterSlip->id,
            'distribution' => $distribution
        ]);
    }

    /**
     * ✅ HELPER: Identify which step failed for better logging
     * Uses exception message patterns to determine failure point
     * 
     * @param \Exception $e
     * @return string
     */
    private function identifyFailedStep(\Exception $e): string
    {
        $message = strtolower($e->getMessage());
        
        if (str_contains($message, 'match') || str_contains($message, 'result')) {
            return 'match_result_update';
        } elseif (str_contains($message, 'load') || str_contains($message, 'slip')) {
            return 'slip_loading';
        } elseif (str_contains($message, 'resolve') || str_contains($message, 'evaluate')) {
            return 'slip_resolution';
        } elseif (str_contains($message, 'write') || str_contains($message, 'persist')) {
            return 'database_write';
        } elseif (str_contains($message, 'stats') || str_contains($message, 'summary')) {
            return 'statistics_building';
        }
        
        return 'unknown';
    }
}

