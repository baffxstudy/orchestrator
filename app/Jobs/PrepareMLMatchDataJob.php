<?php
namespace App\Jobs;

use App\Models\MasterSlip;
use App\Services\ML\MLPayloadBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * PrepareMLMatchDataJob
 *
 * Orchestrates the preparation of ML payload data for a MasterSlip.
 *
 * Key responsibilities:
 * - Load MasterSlip with matches (and pivot data)
 * - Delegate payload building to MLPayloadBuilder
 * - Handle success/failure states
 * - Provide structured logging
 *
 * Note: Match markets are stored in the master_slip_matches pivot table,
 * not as separate relationships.
 */
class PrepareMLMatchDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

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
     * @param MLPayloadBuilder $builder
     * @return array|null
     */
    public function handle(MLPayloadBuilder $builder): ?array
    {
        Log::info('[PrepareMLMatchDataJob] Job started', [
            'master_slip_id' => $this->masterSlipId,
        ]);

        // Load the MasterSlip with matches and team relationships
        $masterSlip = $this->loadMasterSlip();
        if (! $masterSlip) {
            return null;
        }

        // Validate master slip has matches
        if (! $this->validateMasterSlip($masterSlip)) {
            return null;
        }

        // Build the payload
        try {
            $payload = $builder->build($masterSlip);

            Log::info('[PrepareMLMatchDataJob] Payload built successfully', [
                'master_slip_id' => $masterSlip->id,
                'match_count'    => count($payload['matches'] ?? []),
                'total_markets'  => $this->countTotalMarkets($payload),
            ]);

            return $payload;

        } catch (\Throwable $e) {
            $this->handleFailure($masterSlip, $e);
            throw $e;
        }
    }

    /**
     * Load the MasterSlip with matches and their team relationships.
     * The pivot table contains the market data.
     *
     * @return MasterSlip|null
     */
    private function loadMasterSlip(): ?MasterSlip
    {
        $masterSlip = MasterSlip::with([
            'matches.homeTeam',
            'matches.awayTeam',
        ])->find($this->masterSlipId);

        if (! $masterSlip) {
            Log::error('[PrepareMLMatchDataJob] MasterSlip not found', [
                'master_slip_id' => $this->masterSlipId,
            ]);
            return null;
        }

        Log::info('[PrepareMLMatchDataJob] MasterSlip loaded', [
            'master_slip_id' => $masterSlip->id,
            'match_count'    => $masterSlip->matches->count(),
        ]);

        return $masterSlip;
    }

    /**
     * Validate that the MasterSlip has matches to process.
     *
     * @param MasterSlip $masterSlip
     * @return bool
     */
    private function validateMasterSlip(MasterSlip $masterSlip): bool
    {
        if ($masterSlip->matches->isEmpty()) {
            Log::warning('[PrepareMLMatchDataJob] No matches found', [
                'master_slip_id' => $masterSlip->id,
            ]);

            $masterSlip->update(['status' => 'failed']);
            return false;
        }

        return true;
    }

    /**
     * Handle job failure.
     *
     * @param MasterSlip $masterSlip
     * @param \Throwable $e
     * @return void
     */
    private function handleFailure(MasterSlip $masterSlip, \Throwable $e): void
    {
        Log::error('[PrepareMLMatchDataJob] Payload build failed', [
            'master_slip_id' => $masterSlip->id,
            'error'          => $e->getMessage(),
            'trace'          => $e->getTraceAsString(),
        ]);

        $masterSlip->update(['status' => 'failed']);
    }

    /**
     * Count total markets across all matches in the payload.
     *
     * @param array $payload
     * @return int
     */
    private function countTotalMarkets(array $payload): int
    {
        return collect($payload['matches'] ?? [])
            ->sum(fn($match) => count($match['markets'] ?? []));
    }

    /**
     * Called by the queue system when the job fails permanently.
     *
     * @param \Throwable $exception
     * @return void
     */
    public function failed(\Throwable $exception): void
    {
        Log::critical('[PrepareMLMatchDataJob] Job failed permanently', [
            'master_slip_id' => $this->masterSlipId,
            'error'          => $exception->getMessage(),
            'trace'          => $exception->getTraceAsString(),
        ]);

        // Attempt to mark the slip as failed if we can still load it
        $masterSlip = MasterSlip::find($this->masterSlipId);
        if ($masterSlip) {
            $masterSlip->update(['status' => 'failed']);
        }
    }
}
