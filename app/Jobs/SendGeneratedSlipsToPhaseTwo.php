<?php
// app/Jobs/SendGeneratedSlipsToPhaseTwo.php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\MasterSlip;
use Illuminate\Support\Str;

class SendGeneratedSlipsToPhaseTwo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Job configuration
    public $tries = 3;
    public $maxExceptions = 2;
    public $timeout = 60;
    public $backoff = [5, 15, 30];

    public function __construct(
        protected string $masterSlipId
    ) {
    }

    public function handle()
    {
        Log::info('Phase 2 job started', [
            'master_slip_id' => $this->masterSlipId,
            'job_id' => $this->job?->getJobId() ?? 'unknown',
        ]);

        // Load master slip with Phase 1 generated slips
        $masterSlip = MasterSlip::with(['generatedSlips.legs'])
            ->findOrFail($this->masterSlipId);

        // Debug: Check generated slips count
        Log::debug('Master slip loaded', [
            'master_slip_id' => $masterSlip->id,
            'generated_slips_count' => $masterSlip->generatedSlips->count(),
            'first_slip_legs_count' => $masterSlip->generatedSlips->first()->legs->count() ?? 0
        ]);

        // Prevent duplicate Phase 2 processing
        if ($masterSlip->phase_two_status === 'completed') {
            Log::warning('Phase 2 already completed for master slip', [
                'master_slip_id' => $this->masterSlipId
            ]);
            return;
        }

        // Update status to indicate Phase 2 is in progress
        $masterSlip->update([
            'phase_two_status' => 'processing',
            'phase_two_started_at' => now()
        ]);

        try {
            // Prepare Phase 2 payload
            $payload = $this->preparePayload($masterSlip);

            // Log the payload structure
            Log::debug('SPO Payload structure', [
                'payload_keys' => array_keys($payload),
                'generated_slips_count' => count($payload['generated_slips']),
                'has_bankroll' => isset($payload['bankroll']),
                'bankroll_value' => $payload['bankroll'] ?? 'N/A',
                'payload' => json_encode($payload)
            ]);

            // Send to Python Phase 2 engine
            $response = Http::timeout(60)
                ->retry(2, 1000)
                ->post('http://localhost:5000/optimize-portfolio', $payload);

            // Verbose response handling
            if (!$response->successful()) {
                Log::debug('response from slip portfolio optimizer', [
                'response' => json_encode($response),
                ]);

                $errorBody = $response->body();
                $errorData = json_decode($errorBody, true);

                $errorMessage = "SPO engine HTTP error: {$response->status()}. ";
                $errorMessage .= "Response: " . ($errorData['detail'] ?? $errorBody);

                Log::error('SPO HTTP error', [
                    'status' => $response->status(),
                    'error_detail' => $errorData['detail'] ?? 'No detail',
                    'full_response' => $errorBody
                ]);

                throw new \Exception($errorMessage);
            }

            $spoResponse = $response->json();

            // Debug log the response structure
            Log::debug('SPO Response structure', [
                'response_keys' => array_keys($spoResponse),
                'has_final_slips' => isset($spoResponse['final_slips']),
                'final_slips_count' => isset($spoResponse['final_slips']) ? count($spoResponse['final_slips']) : 0,
                'has_metrics' => isset($spoResponse['metrics']),
                'engine_info' => $spoResponse['engine'] ?? 'unknown'
            ]);

            // Check if SPO failed but returned 200
            if (isset($spoResponse['status']) && $spoResponse['status'] === 'error') {
                $errorMessage = "SPO optimization failed: " . ($spoResponse['message'] ?? 'Unknown error');
                Log::error('SPO error response', [
                    'error_message' => $errorMessage,
                    'full_response' => $spoResponse
                ]);
                throw new \Exception($errorMessage);
            }

            // Validate final slips exist
            if (!isset($spoResponse['final_slips'])) {
                // Check for fallback response
                if (isset($spoResponse['generated_slips'])) {
                    Log::warning('SPO returned fallback response (using generated_slips)', [
                        'slips_count' => count($spoResponse['generated_slips'])
                    ]);
                    $spoResponse['final_slips'] = $spoResponse['generated_slips'];
                } else {
                    $errorMessage = "SPO response missing 'final_slips'. Response structure: " .
                        json_encode(array_keys($spoResponse));
                    Log::error('SPO missing final_slips', [
                        'response_structure' => $spoResponse
                    ]);
                    throw new \Exception($errorMessage);
                }
            }

            // Ensure we have slips
            if (empty($spoResponse['final_slips'])) {
                $errorMessage = "SPO returned empty slip array. ";
                $errorMessage .= "Response sample: " . substr(json_encode($spoResponse), 0, 500);

                Log::error('SPO empty slips', [
                    'response_sample' => substr(json_encode($spoResponse), 0, 500)
                ]);

                throw new \Exception($errorMessage);
            }

            // Check for exactly 20 slips (SPO requirement)
            $slipCount = count($spoResponse['final_slips']);
            if ($slipCount !== 20) {
                // Get first slip sample for debugging
                $firstSlipSample = $spoResponse['final_slips'][0] ?? null;

                $errorMessage = "SPO returned invalid output. Expected 20 slips, got {$slipCount}. ";
                $errorMessage .= "First slip sample: " . ($firstSlipSample ?
                    json_encode(array_keys($firstSlipSample)) : 'No slips');

                Log::error('SPO wrong slip count', [
                    'expected' => 20,
                    'actual' => $slipCount,
                    'first_slip_keys' => $firstSlipSample ? array_keys($firstSlipSample) : [],
                    'engine' => $spoResponse['engine'] ?? 'unknown'
                ]);

                throw new \Exception($errorMessage);
            }

            // Validate slip structure
            $firstSlip = $spoResponse['final_slips'][0] ?? null;
            if ($firstSlip && !isset($firstSlip['slip_id'])) {
                Log::error('SPO slip missing required fields', [
                    'first_slip_keys' => array_keys($firstSlip)
                ]);
                throw new \Exception("SPO slip missing required 'slip_id' field");
            }

            Log::info('SPO Optimization completed successfully', [
                'master_slip_id' => $this->masterSlipId,
                'slips_count' => count($spoResponse['final_slips']),
                'coverage_score' => $spoResponse['metrics']['coverage_score'] ?? 'N/A',
                'risk_distribution' => $spoResponse['metrics']['risk_distribution'] ?? 'N/A',
                'engine' => $spoResponse['engine'] ?? 'unknown',
                'engine_version' => $spoResponse['engine_version'] ?? 'unknown'
            ]);

            // Send to callback URL
            $callbackResponse = Http::post('http://localhost:8000/api/spo-callback', $spoResponse);

            if (!$callbackResponse->successful()) {
                Log::warning('SPO callback failed', [
                    'callback_status' => $callbackResponse->status(),
                    'callback_response' => $callbackResponse->body()
                ]);
            }

            // Update master slip status
            $masterSlip->update([
                'phase_two_status' => 'completed',
                'phase_two_completed_at' => now(),
                'coverage_score' => $spoResponse['metrics']['coverage_score'] ?? null
            ]);

        } catch (\Exception $e) {
            // Verbose error logging
            Log::error('Phase 2 job failed with details', [
                'master_slip_id' => $this->masterSlipId,
                'error_message' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine(),
                'error_trace' => $e->getTraceAsString(),
                'generated_slips_count' => $masterSlip->generatedSlips->count() ?? 0,
                'payload_sample' => isset($payload) ? [
                    'bankroll' => $payload['bankroll'] ?? null,
                    'slip_count' => count($payload['generated_slips'] ?? [])
                ] : 'No payload'
            ]);

            // Update master slip status
            $masterSlip->update([
                'phase_two_status' => 'failed',
                'phase_two_failed_at' => now(),
                'phase_two_error' => substr($e->getMessage(), 0, 500) // Store more characters
            ]);

            // Re-throw to trigger job retry
            throw $e;
        }
    }

    protected function preparePayload(MasterSlip $masterSlip): array
    {
        // Check if we have enough slips
        if ($masterSlip->generatedSlips->count() < 20) {
            Log::error('Not enough generated slips for SPO', [
                'required' => 20,
                'available' => $masterSlip->generatedSlips->count()
            ]);
        }

        $payload = [
            'bankroll' => (float) ($masterSlip->bankroll ?? $masterSlip->stake ?? 1000),
            'generated_slips' => $masterSlip->generatedSlips->map(function ($slip) {
                // Validate slip has legs
                if ($slip->legs->isEmpty()) {
                    Log::warning('Generated slip has no legs', [
                        'slip_id' => $slip->slip_id
                    ]);
                }

                return [
                    'slip_id' => (string) $slip->slip_id,
                    'legs' => $slip->legs->map(function ($leg) {
                        return [
                            'match_id' => (string) $leg->match_id,
                            'market' => (string) $leg->market,
                            'selection' => (string) $leg->selection,
                            'odds' => (float) $leg->odds
                        ];
                    })->toArray(),
                    'total_odds' => (float) $slip->total_odds,
                    'confidence_score' => (float) $slip->confidence_score,
                    'stake' => (float) $slip->stake,
                    'risk_level' => (string) ($slip->risk_level ?? 'Medium')
                ];
            })->toArray(),
            'constraints' => [
                'final_slips' => 20,
                'allow_mixed_risk' => true
            ]
        ];

        // Log payload validation
        Log::debug('SPO Payload validation', [
            'total_slips' => count($payload['generated_slips']),
            'slip_sample' => $payload['generated_slips'][0] ?? 'No slips',
            'bankroll' => $payload['bankroll'],
            'all_slip_ids' => array_column($payload['generated_slips'], 'slip_id')
        ]);

        return $payload;
    }

    public function failed(\Throwable $exception)
    {
        // Final failure handler after all retries
        Log::critical('Phase 2 job failed after all retries with full context', [
            'master_slip_id' => $this->masterSlipId,
            'error_message' => $exception->getMessage(),
            'error_file' => $exception->getFile(),
            'error_line' => $exception->getLine(),
            'job_id' => $this->job?->getJobId() ?? 'unknown',
            'timestamp' => now()->toISOString(),
            'retry_count' => $this->attempts()
        ]);

        // Update master slip to failed state
        MasterSlip::where('id', $this->masterSlipId)->update([
            'phase_two_status' => 'failed',
            'phase_two_failed_at' => now(),
            'phase_two_error' => substr($exception->getMessage(), 0, 500)
        ]);
    }
}