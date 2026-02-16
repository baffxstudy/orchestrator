<?php

namespace App\Jobs;

use App\Models\MasterSlip;
use App\Services\ML\MLPayloadBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * GenerateAlternativeSlipsJob
 *
 * Orchestrates the generation of alternative betting slips by:
 * 1. Building the ML payload from the MasterSlip
 * 2. Dispatching the payload to the Python ML engine
 * 3. Updating the MasterSlip status
 */
class GenerateAlternativeSlipsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $retryAfter = 30;
    protected int $masterSlipId;

    /**
     * Create a new job instance.
     *
     * @param int $masterSlipId
     */
    public function __construct(int $masterSlipId)
    {
        $this->masterSlipId = $masterSlipId;
    }

    /**
     * Execute the job.
     *
     * @param MLPayloadBuilder $payloadBuilder
     * @return array
     */
    public function handle(MLPayloadBuilder $payloadBuilder): array
    {
        Log::info('[GenerateAlternativeSlipsJob] Starting job', [
            'master_slip_id' => $this->masterSlipId
        ]);

        DB::beginTransaction();

        try {
            // Load MasterSlip with all required relationships
            $masterSlip = $this->loadMasterSlip();

            if (!$masterSlip) {
                throw new \RuntimeException("MasterSlip {$this->masterSlipId} not found");
            }

            // Validate MasterSlip has matches
            if ($masterSlip->matches->isEmpty()) {
                Log::warning('[GenerateAlternativeSlipsJob] No matches found', [
                    'master_slip_id' => $this->masterSlipId
                ]);

                $masterSlip->update(['status' => 'failed']);
                DB::commit();

                return [
                    'success' => false,
                    'master_slip_id' => $this->masterSlipId,
                    'error' => 'No matches found'
                ];
            }

            // Build ML payload
            Log::info('[GenerateAlternativeSlipsJob] Building ML payload...');
            $mlPayload = $payloadBuilder->build($masterSlip);

            // Verify payload structure
            $matchCount = count($mlPayload['matches'] ?? []);
            $isValidStructure = $this->validatePayloadStructure($mlPayload);

            Log::info('[GenerateAlternativeSlipsJob] ML payload built', [
                'master_slip_id' => $this->masterSlipId,
                'match_count' => $matchCount,
                'structure_valid' => $isValidStructure,
            ]);

            if (!$isValidStructure) {
                throw new \RuntimeException('Invalid ML payload structure');
            }

            if ($matchCount === 0) {
                throw new \RuntimeException('No valid matches in payload');
            }

            // Dispatch to Python engine
            Log::info('[GenerateAlternativeSlipsJob] Dispatching to Python engine...');
            ProcessPythonRequest::dispatch($this->masterSlipId, $mlPayload);

            // Update MasterSlip status
            $masterSlip->update([
                'status' => 'processing',
                'engine_status' => 'dispatched',
                'processing_started_at' => now(),
            ]);

            DB::commit();

            Log::info('[GenerateAlternativeSlipsJob] Job completed successfully', [
                'master_slip_id' => $this->masterSlipId,
                'match_count' => $matchCount
            ]);

            return [
                'success' => true,
                'master_slip_id' => $this->masterSlipId,
                'match_count' => $matchCount
            ];

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[GenerateAlternativeSlipsJob] Job failed', [
                'master_slip_id' => $this->masterSlipId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // Update master slip status
            $masterSlip = MasterSlip::find($this->masterSlipId);
            if ($masterSlip) {
                $masterSlip->update(['status' => 'failed']);
            }

            throw $e;
        }
    }

    /**
     * Load the MasterSlip with all required relationships.
     *
     * @return MasterSlip|null
     */
    private function loadMasterSlip(): ?MasterSlip
    {
        $masterSlip = MasterSlip::with([
            'matches.homeTeam',
            'matches.awayTeam',
            'matches.matchMarkets.market',
            'matches.matchMarkets.outcomes',
        ])->find($this->masterSlipId);

        if (!$masterSlip) {
            Log::error('[GenerateAlternativeSlipsJob] MasterSlip not found', [
                'master_slip_id' => $this->masterSlipId,
            ]);
            return null;
        }

        Log::info('[GenerateAlternativeSlipsJob] MasterSlip loaded', [
            'master_slip_id' => $masterSlip->id,
            'match_count' => $masterSlip->matches->count(),
        ]);

        return $masterSlip;
    }

    /**
     * Validate the ML payload has the expected structure.
     *
     * @param array $payload
     * @return bool
     */
    private function validatePayloadStructure(array $payload): bool
    {
        return isset(
            $payload['master_slip_id'],
            $payload['stake'],
            $payload['strategy'],
            $payload['matches']
        ) && is_array($payload['matches']);
    }

    /**
     * Called by the queue system when the job fails permanently.
     *
     * @param \Throwable $exception
     * @return void
     */
    public function failed(\Throwable $exception): void
    {
        Log::critical('[GenerateAlternativeSlipsJob] Job failed permanently', [
            'master_slip_id' => $this->masterSlipId,
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString()
        ]);

        // Attempt to mark the slip as failed
        $masterSlip = MasterSlip::find($this->masterSlipId);
        if ($masterSlip) {
            $masterSlip->update([
                'status' => 'failed',
                'engine_status' => 'error'
            ]);
        }
    }
}