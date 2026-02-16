<?php
namespace App\Services\ML;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MLTrainingClient
{
    private string $mlServiceBaseUrl;
    private int $timeout;
    private int $retryAttempts;

    public function __construct()
    {
        $this->mlServiceBaseUrl = Config::get('services.ml.base_url', 'http://localhost:8000');
        $this->timeout          = Config::get('services.ml.timeout', 30);
        $this->retryAttempts    = Config::get('services.ml.retry_attempts', 3);
    }

    /**
     * Send training dataset to the Python ML service.
     *
     * @return  array   The parsed JSON response body on success.
     * @throws  \RuntimeException   On connection failure, non-2xx
     *                              status, or any other transport error.
     */
    public function sendTrainingData(array $payload): array
    {
        $url = rtrim($this->mlServiceBaseUrl, '/') . '/train';

        Log::info('[ML CLIENT] Sending training data to Python service', [
            'url'             => $url,
            'dataset_version' => $payload['dataset_version'] ?? 'unknown',
            'slip_count'      => count($payload['slips'] ?? []),
        ]);

        try {
            $response = Http::timeout($this->timeout)
                ->retry($this->retryAttempts, 1000)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                    'X-Request-ID' => uniqid('ml_train_', true),
                ])
                ->post($url, $payload);

            return $this->handleResponse($response);

        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::error('[ML CLIENT] Connection to ML service failed', [
                'url'   => $url,
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException(
                'Failed to connect to ML training service: ' . $e->getMessage(),
                0,
                $e
            );

        } catch (\Illuminate\Http\Client\RequestException $e) {
            Log::error('[ML CLIENT] Request to ML service failed', [
                'url'         => $url,
                'status_code' => $e->response?->status(),
                'error'       => $e->getMessage(),
            ]);

            throw new \RuntimeException(
                'ML training service request failed: ' . $e->getMessage(),
                0,
                $e
            );

        } catch (\Exception $e) {
            Log::error('[ML CLIENT] Unexpected error sending training data', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw new \RuntimeException(
                'Failed to send training data: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Interpret the HTTP response.
     *
     * 2xx  →  return the parsed body.
     * 4xx/5xx  →  throw.  Previously this returned a success=false
     * array that the controller never inspected, so a 422 from
     * Python (e.g. a Pydantic validation failure) would surface as
     * a 200 "trained" response to Laravel's caller.  That path is
     * closed now.
     *
     * @throws  \RuntimeException   On any non-2xx status.
     */
    private function handleResponse(Response $response): array
    {
        if ($response->successful()) {
            $body = $response->json();

            Log::info('[ML CLIENT] ML service responded successfully', [
                'status_code'   => $response->status(),
                'response_keys' => array_keys($body ?? []),
            ]);

            return $body ?? ['status' => 'trained'];
        }

        // ── non-2xx: log everything, then throw ───────────────────
        $statusCode = $response->status();
        $body       = $response->body();

        Log::warning('[ML CLIENT] ML service responded with error', [
            'status_code'   => $statusCode,
            'response_body' => $body,
        ]);

        // Try to surface Python's own error detail if it sent one
        $detail = '';
        $parsed = $response->json();
        if (is_array($parsed) && isset($parsed['detail'])) {
            $detail = is_string($parsed['detail'])
                ? $parsed['detail']
                : json_encode($parsed['detail']);
        }

        throw new \RuntimeException(
            "ML service returned HTTP {$statusCode}"
            . ($detail ? ": {$detail}" : '')
        );
    }

    /**
     * Probe the ML service health endpoint.
     */
    public function testConnection(): bool
    {
        try {
            $url      = rtrim($this->mlServiceBaseUrl, '/') . '/health';
            $response = Http::timeout(5)->get($url);

            return $response->successful();

        } catch (\Exception $e) {
            Log::warning('[ML CLIENT] Connection test failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
