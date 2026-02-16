<?php
// App/Jobs/ProcessMasterSlipPipelineJob.php
namespace App\Jobs;

use App\Models\MasterSlip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessMasterSlipPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $masterSlipId;

    public function __construct(int $masterSlipId)
    {
        $this->masterSlipId = $masterSlipId;
    }

    public function handle(): void
    {
        $cid   = (string) Str::uuid();
        $start = microtime(true);
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('🔄 ProcessMasterSlipPipelineJob start');

        // Obtain a row lock – prevents two workers from processing the same slip.
        $masterSlip = DB::transaction(fn() => MasterSlip::where('id', $this->masterSlipId)
                ->where('status', 'draft') // Only process if status is 'draft';

                ->lockForUpdate()
                ->first());

        if (! $masterSlip) {
            Log::warning('Slip not draft or not found – skipping orchestration', [
                'master_slip_id' => $this->masterSlipId,
            ]);
            return;
        }

        $masterSlip->update(['status' => MasterSlip::STATUS_PROCESSING]);

        // Next stage
        PreparePayloadJob::dispatch($masterSlip->id);

        $duration = round(microtime(true) - $start, 3);
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('✅ ProcessMasterSlipPipelineJob completed', ['duration_sec' => $duration]);
    }

    public function failed(Throwable $e): void
    {
        Log::withContext(['master_slip_id' => $this->masterSlipId])
            ->critical('🚨 ProcessMasterSlipPipelineJob failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

        optional(MasterSlip::find($this->masterSlipId))
            ->update(['status' => MasterSlip::STATUS_FAILED]);
    }
}
