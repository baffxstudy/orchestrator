<?php

namespace App\Jobs;

use App\Models\MasterSlip;
use App\Models\MasterSlipMatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CloneMasterSlipVerbatimJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $sourceMasterSlipId;

    public function __construct(int $sourceMasterSlipId)
    {
        $this->sourceMasterSlipId = $sourceMasterSlipId;
    }

    public function handle(): void
    {
        Log::info('🧬 Starting VERBATIM MasterSlip clone', [
            'source_master_slip_id' => $this->sourceMasterSlipId,
        ]);

        DB::beginTransaction();

        try {
            /** @var MasterSlip $source */
            $source = MasterSlip::with('masterSlipMatches')
                ->findOrFail($this->sourceMasterSlipId);

            /*
             |--------------------------------------------------------------------------
             | 1️⃣ Clone MasterSlip row (verbatim data copy)
             |--------------------------------------------------------------------------
             */
            $clone = $source->replicate();

            // Reset execution + resolution state ONLY
            $clone->status = 'draft';
            $clone->engine_status = 'pending';
            $clone->resolution_state = 'unresolved';
            $clone->processing_started_at = null;
            $clone->processing_completed_at = null;
            $clone->resolved_at = null;
            $clone->total_generated_slips = 0;
            $clone->best_alternative_slip_id = null;

            $clone->created_at = now();
            $clone->updated_at = now();

            $clone->save();

            /*
             |--------------------------------------------------------------------------
             | 2️⃣ Clone ALL master_slip_matches rows
             |--------------------------------------------------------------------------
             | SAME match_id
             | SAME market_id
             | SAME outcome_id
             | SAME selection
             |--------------------------------------------------------------------------
             */
            foreach ($source->masterSlipMatches as $pivot) {

                $newPivot = $pivot->replicate();
                $newPivot->master_slip_id = $clone->id;
                $newPivot->created_at = now();
                $newPivot->updated_at = now();
                $newPivot->save();
            }

            DB::commit();

            Log::info('✅ MasterSlip cloned VERBATIM', [
                'source_master_slip_id' => $source->id,
                'new_master_slip_id' => $clone->id,
                'matches_copied' => $source->masterSlipMatches->count(),
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::critical('💥 MasterSlip verbatim clone FAILED', [
                'source_master_slip_id' => $this->sourceMasterSlipId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
