<?php
// App/Jobs/DispatchToPythonEngineJob.php
namespace App\Jobs;

use App\Models\MasterSlip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DispatchToPythonEngineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ENGINE_ENDPOINT = 'http://localhost:5000/api/v1/generate-slips';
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
            ->info('🚀 DispatchToPythonEngineJob start');

        $masterSlip = MasterSlip::find($this->masterSlipId);
        if (! $masterSlip) {
            Log::error('MasterSlip not found in DispatchToPythonEngineJob', ['master_slip_id' => $this->masterSlipId]);
            return;
        }

        // Idempotency guard – only send once while status is ENGINE_SENT
        if ($masterSlip->status !== MasterSlip::STATUS_ENGINE_SENT) {
            Log::warning('DispatchToPythonEngineJob skipped – invalid status', [
                'master_slip_id' => $this->masterSlipId,
                'status'         => $masterSlip->status,
            ]);
            return;
        }

        $payload = $masterSlip->payload_json
            ? json_decode($masterSlip->payload_json, true)
            : null;

        if (empty($payload)) {
            Log::error('No payload available for engine dispatch', ['master_slip_id' => $this->masterSlipId]);
            $masterSlip->update(['status' => MasterSlip::STATUS_FAILED]);
            return;
        }

        // Log payload before sending
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('📤 Sending payload to engine', ['payload' => json_encode($payload, JSON_PRETTY_PRINT)]);

        // HTTP request (timeout + Laravel retry)
        try {
            $response = Http::timeout(15)
                ->retry(3, 1000) // 3 attempts, 1 s pause
                ->post(self::ENGINE_ENDPOINT, $payload);
        } catch (Throwable $e) {
            Log::error('Engine HTTP request threw exception', [
                'master_slip_id' => $this->masterSlipId,
                'error'          => $e->getMessage(),
            ]);
            $masterSlip->update(['status' => MasterSlip::STATUS_FAILED]);
            throw $e; // let queue handle retry logic
        }

        if (! $response->successful()) {
            Log::error('Engine responded with error status', [
                'master_slip_id' => $this->masterSlipId,
                'http_status'    => $response->status(),
                'body'           => $response->body(),
            ]);
            $masterSlip->update(['status' => MasterSlip::STATUS_FAILED]);
            throw new \RuntimeException('Engine returned HTTP ' . $response->status());
        }

        $engineResult = $response->json();

        // Store raw response (optional)
        $masterSlip->update(['engine_response' => json_encode($engineResult)]);

        // Next stage – persist the engine result
        StoreEngineResultJob::dispatch($this->masterSlipId, $engineResult);

        $duration = round(microtime(true) - $start, 3);
        Log::withContext(['master_slip_id' => $this->masterSlipId, 'cid' => $cid])
            ->info('✅ DispatchToPythonEngineJob completed', ['duration_sec' => $duration]);
    }

    public function failed(Throwable $e): void
    {
        Log::withContext(['master_slip_id' => $this->masterSlipId])
            ->critical('🚨 DispatchToPythonEngineJob failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

        optional(MasterSlip::find($this->masterSlipId))
            ->update(['status' => MasterSlip::STATUS_FAILED]);
    }
}