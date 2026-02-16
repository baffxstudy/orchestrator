<?php

namespace App\Jobs;

use App\Models\MasterSlip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProcessPythonRequest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $retryAfter = 30;
    
    protected int $masterSlipId;
    protected array $payload;
    protected string $pythonEngineUrl = 'http://localhost:5000/api/v1/generate-slips';

    public function __construct(int $masterSlipId, array $payload)
    {
        $this->masterSlipId = $masterSlipId;
        $this->payload = $payload;
    }

    public function handle(): void
    {
        Log::info('🚀 Starting ProcessPythonRequest', [
            'master_slip_id' => $this->masterSlipId
        ]);

        try {
            // Validate the payload has the exact structure needed
            $this->validatePayload();
            
            // Log the exact payload being sent
            $this->logPayload();
            
            // Send to Python engine
            $response = Http::timeout(30)
                ->retry(2, 100)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($this->pythonEngineUrl, $this->payload);

            if ($response->failed()) {
                Log::error('❌ Python request failed', [
                    'master_slip_id' => $this->masterSlipId,
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
                $response->throw();
            }

            Log::info('✅ Python request succeeded', [
                'master_slip_id' => $this->masterSlipId,
                'response' => $response->json()
            ]);

            $this->updateMasterSlipStatus('completed');

        } catch (\Exception $e) {
            Log::error('❌ ProcessPythonRequest failed', [
                'master_slip_id' => $this->masterSlipId,
                'error' => $e->getMessage()
            ]);
            $this->updateMasterSlipStatus('failed', $e->getMessage());
            throw $e;
        }
    }

    private function validatePayload(): void
    {
        if (!isset($this->payload['master_slip'])) {
            throw new \RuntimeException('Payload missing master_slip key');
        }

        if (!isset($this->payload['master_slip']['matches'])) {
            throw new \RuntimeException('Payload missing matches array');
        }

        if (!isset($this->payload['master_slip']['master_slip_id'])) {
            throw new \RuntimeException('Payload missing master_slip_id');
        }

        Log::info('✅ Payload validation passed', [
            'master_slip_id' => $this->masterSlipId,
            'match_count' => count($this->payload['master_slip']['matches'])
        ]);
    }

    private function logPayload(): void
    {
        $matches = $this->payload['master_slip']['matches'] ?? [];
        $matchCount = count($matches);
        
        Log::info('📤 FINAL PAYLOAD TO PYTHON', [
            'master_slip_id' => $this->masterSlipId,
            'structure' => [
                'master_slip' => [
                    'master_slip_id' => $this->payload['master_slip']['master_slip_id'] ?? null,
                    'stake' => $this->payload['master_slip']['stake'] ?? null,
                    'strategy' => $this->payload['master_slip']['strategy'] ?? null,
                    'matches_count' => $matchCount
                ]
            ]
        ]);

        // Log first match as sample
        if ($matchCount > 0) {
            $firstMatch = $matches[0];
            Log::debug('📊 First match sample', [
                'match_id' => $firstMatch['match_id'] ?? null,
                'home_team' => $firstMatch['home_team'] ?? null,
                'away_team' => $firstMatch['away_team'] ?? null,
                'markets_count' => count($firstMatch['match_markets'] ?? [])
            ]);

            // Log first market as sample
            if (!empty($firstMatch['match_markets'][0])) {
                $firstMarket = $firstMatch['match_markets'][0];
                Log::debug('📊 First market sample', [
                    'market_type' => $firstMarket['market_type'] ?? null,
                    'outcomes_count' => count($firstMarket['outcomes'] ?? [])
                ]);
            }
        }

        // Log full payload at debug level (careful with large payloads)
        if ($matchCount > 0 && app()->environment('local')) {
            Log::debug('📦 FULL PAYLOAD', [
                'payload' => json_encode($this->payload, JSON_PRETTY_PRINT)
            ]);
        }
    }

    private function updateMasterSlipStatus(string $status, ?string $error = null): void
    {
        try {
            $masterSlip = MasterSlip::find($this->masterSlipId);
            if ($masterSlip) {
                $masterSlip->engine_status = $status;
                if ($error) {
                    $masterSlip->phase_two_error = $error;
                    $masterSlip->phase_two_failed_at = now();
                }
                $masterSlip->save();
            }
        } catch (\Exception $e) {
            Log::error('Failed to update master slip status', [
                'master_slip_id' => $this->masterSlipId,
                'error' => $e->getMessage()
            ]);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('💥 ProcessPythonRequest failed permanently', [
            'master_slip_id' => $this->masterSlipId,
            'error' => $exception->getMessage()
        ]);
        
        $this->updateMasterSlipStatus('failed_permanent', $exception->getMessage());
    }
}