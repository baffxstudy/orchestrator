<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MasterSlip;
use App\Models\OptimizedSlip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PhaseTwoCallbackController extends Controller
{
    public function handle(Request $request, $masterSlipId = null)
    {
        Log::info('🧠 Phase 2 SPO callback received', [
            'ip' => $request->ip(),
            'payload_size' => strlen($request->getContent()),
            'keys' => array_keys($request->all()),
        ]);

        $payload = $request->all();

        /* -----------------------------
         | 1. BASIC PAYLOAD SANITY
         ------------------------------*/
        if (!($payload['success'] ?? false)) {
            Log::error('❌ SPO callback missing success=true');
            return response()->json(['error' => 'Invalid SPO payload'], 422);
        }

        if (!isset($payload['spo_result'])) {
            Log::error('❌ SPO callback missing spo_result');
            return response()->json(['error' => 'Missing spo_result'], 422);
        }

        $spo = $payload['spo_result'];

        /* -----------------------------
         | 2. MASTER SLIP RESOLUTION
         ------------------------------*/
        $resolvedMasterSlipId =
            $payload['master_slip_id']
            ?? $spo['master_slip_id']
            ?? $masterSlipId;

        if (!$resolvedMasterSlipId) {
            Log::error('❌ Cannot resolve master_slip_id');
            return response()->json(['error' => 'master_slip_id required'], 400);
        }

        $masterSlip = MasterSlip::find($resolvedMasterSlipId);

        if (!$masterSlip) {
            Log::error('❌ Master slip not found', [
                'master_slip_id' => $resolvedMasterSlipId
            ]);
            return response()->json(['error' => 'Master slip not found'], 404);
        }

        /* -----------------------------
         | 3. VALIDATION (STRICT BUT REAL)
         ------------------------------*/
        $validator = Validator::make($spo, [
            'engine' => 'required|string',
            'engine_version' => 'required|string',
            'final_slips' => 'required|array|min:1',
            'final_slips.*.slip_id' => 'required|string',
            'final_slips.*.legs' => 'required|array|min:1',
            'final_slips.*.total_odds' => 'required|numeric|min:1',
            'final_slips.*.confidence_score' => 'required|numeric|min:0|max:1',
            'final_slips.*.stake' => 'required|numeric|min:0',
            'metrics' => 'required|array',
            'metrics.coverage_score' => 'required|numeric|min:0|max:1',
        ]);

        if ($validator->fails()) {
            Log::error('❌ SPO validation failed', [
                'errors' => $validator->errors()->toArray()
            ]);
            return response()->json(['errors' => $validator->errors()], 422);
        }

        /* -----------------------------
         | 4. TRANSACTIONAL STORAGE
         ------------------------------*/
        DB::transaction(function () use ($masterSlip, $spo) {

            // Idempotency: clear old optimized slips
            $masterSlip->optimizedSlips()->delete();

            foreach ($spo['final_slips'] as $slip) {
                try {
                    // Preserve original Python slip_id
                    $pythonSlipId = $slip['slip_id'];

                    // Deterministic, scoped ID for optimized slips
                    $scopedSlipId = "OS{$masterSlip->id}_{$pythonSlipId}";

                    // Safety check (cheap and explicit)
                    $exists = OptimizedSlip::where('slip_id', $scopedSlipId)->exists();

                    if ($exists) {
                        Log::warning('Duplicate optimized slip detected, skipping', [
                            'master_slip_id' => $masterSlip->id,
                            'python_slip_id' => $pythonSlipId,
                            'scoped_slip_id' => $scopedSlipId,
                        ]);
                        continue;
                    }

                    // Create optimized slip
                    $optimized = OptimizedSlip::create([
                        'master_slip_id' => $masterSlip->id,
                        'slip_id' => $scopedSlipId,     // DB-safe ID
                        'total_odds' => $slip['total_odds'],
                        'confidence_score' => $slip['confidence_score'],
                        'stake' => $slip['stake'],
                        'possible_return' => $slip['stake'] * $slip['total_odds'],

                        // SPO fields (safe defaults)
                        'risk_category' => $slip['risk_category'] ?? 'unknown',
                        'true_risk_score' => $slip['true_risk_score'] ?? null,
                        'diversity_score' => $slip['diversity_score'] ?? null,
                        'coverage_role' => $slip['coverage_role'] ?? 'core',
                        'original_risk_level' => $slip['original_risk_level'] ?? null,

                        // Optional but recommended for traceability
                        'raw_data' => array_merge($slip, [
                            'python_slip_id' => $pythonSlipId,
                        ]),
                    ]);

                    // Store legs
                    foreach ($slip['legs'] as $leg) {
                        $optimized->legs()->create([
                            'match_id' => $leg['match_id'],
                            'market' => $leg['market'],
                            'selection' => $leg['selection'],
                            'odds' => $leg['odds'],
                            'is_fallback' => false,
                        ]);
                    }

                } catch (\Throwable $e) {
                    Log::error('❌ Failed to store optimized slip', [
                        'master_slip_id' => $masterSlip->id,
                        'python_slip_id' => $slip['slip_id'] ?? 'unknown',
                        'error' => $e->getMessage(),
                    ]);
                }
            }


            $masterSlip->update([
                'phase_two_status' => 'completed',
                'phase_two_completed_at' => now(),
                'coverage_score' => $spo['metrics']['coverage_score'],
                'phase_two_metrics' => [
                    'engine' => $spo['engine'],
                    'engine_version' => $spo['engine_version'],
                    'metrics' => $spo['metrics'],
                    'processed_at' => now()->toISOString(),
                ],
            ]);
        });

        Log::info('✅ Phase 2 optimized slips stored successfully', [
            'master_slip_id' => $masterSlip->id,
            'optimized_slips' => count($spo['final_slips']),
        ]);

        return response()->json([
            'status' => 'ok',
            'stored_slips' => count($spo['final_slips']),
            'master_slip_id' => $masterSlip->id,
        ]);
    }
}