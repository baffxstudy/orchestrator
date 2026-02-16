<?php
// App/Jobs/PreparePayloadJob.php
namespace App\Jobs;

use App\Models\MasterSlip;
use App\Services\ML\MLPayloadBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PreparePayloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $masterSlipId;

    public function __construct(int $masterSlipId)
    {
        $this->masterSlipId = $masterSlipId;
    }

    public function handle(MLPayloadBuilder $builder): void
    {
        $cid   = (string) Str::uuid();
        $start = microtime(true);
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('🔧 PreparePayloadJob start');

        $masterSlip = MasterSlip::find($this->masterSlipId);
        if (! $masterSlip) {
            Log::error('MasterSlip missing in PreparePayloadJob', ['master_slip_id' => $this->masterSlipId]);
            return;
        }

        if ($masterSlip->status !== MasterSlip::STATUS_PROCESSING) {
            Log::warning('PreparePayloadJob skipped – unexpected status', [
                'master_slip_id' => $this->masterSlipId,
                'status'         => $masterSlip->status,
            ]);
            return;
        }

        try {
            $payload = $builder->build($masterSlip);
        } catch (\Throwable $e) {
            Log::error('Payload validation failed', [
                'master_slip_id' => $this->masterSlipId,
                'error'          => $e->getMessage(),
            ]);
            $masterSlip->update(['status' => MasterSlip::STATUS_FAILED]);
            return;
        }

        // Persist the JSON (optional – column may not exist)
        if (property_exists($masterSlip, 'payload_json')) {
            $masterSlip->update(['payload_json' => json_encode($payload)]);
        }

        $masterSlip->update(['status' => MasterSlip::STATUS_ENGINE_SENT]);

        // Next stage – calls the Python engine
        DispatchToPythonEngineJob::dispatch($this->masterSlipId);

        $duration = round(microtime(true) - $start, 3);
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('✅ PreparePayloadJob completed', ['duration_sec' => $duration]);
    }

    public function failed(Throwable $e): void
    {
        Log::withContext(['master_slip_id' => $this->masterSlipId])
            ->critical('🚨 PreparePayloadJob failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

        optional(MasterSlip::find($this->masterSlipId))
            ->update(['status' => MasterSlip::STATUS_FAILED]);
    }
}
