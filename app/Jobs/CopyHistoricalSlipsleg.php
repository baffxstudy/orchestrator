<?php

namespace App\Jobs;

// use App\Models\HistoricalSlip;
use App\Models\MatchModel;
use App\Models\MasterSlip;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class CopyHistoricalSlipsleg implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('Starting ResetMatchAndMasterSlipState job');

        try {
            // 1️⃣ Update all matches to scheduled
            $updatedMatches = MatchModel::query()
                ->update([
                    'status' => 'scheduled',
                ]);

            Log::info('Matches status reset completed', [
                'updated_matches_count' => $updatedMatches,
            ]);

            // 2️⃣ Update all master slips to unresolved
            $updatedMasterSlips = MasterSlip::query()
                ->update([
                    'resolution_state' => 'unresolved',
                ]);

            Log::info('Master slips resolution_state reset completed', [
                'updated_master_slips_count' => $updatedMasterSlips,
            ]);

            Log::info('ResetMatchAndMasterSlipState job completed successfully');

        } catch (\Throwable $e) {
            Log::critical('ResetMatchAndMasterSlipState job failed', [
                'error' => $e->getMessage(),
            ]);

            throw $e; // rethrow so the job is marked as failed
        }
    }
}