<?php

namespace App\Services\SlipResolution\DTO;

use Illuminate\Support\Collection;

final class ResolutionResult
{
    public int $masterSlipId;
    public int $generatedSlipsCount;
    public int $historicalSlipsCount;
    public array $resultDistribution;
    public Collection $historicalSlipModels; // Eloquent models of created HistoricalSlip (if persisted)
    public array $errors; // any non-fatal errors

    public function __construct(
        int $masterSlipId,
        int $generatedSlipsCount,
        int $historicalSlipsCount,
        array $resultDistribution,
        Collection $historicalSlipModels,
        array $errors = []
    ) {
        $this->masterSlipId = $masterSlipId;
        $this->generatedSlipsCount = $generatedSlipsCount;
        $this->historicalSlipsCount = $historicalSlipsCount;
        $this->resultDistribution = $resultDistribution;
        $this->historicalSlipModels = $historicalSlipModels;
        $this->errors = $errors;
    }

    public function toArray(): array
    {
        return [
            'generated_slips' => $this->generatedSlipsCount,
            'historical_slips' => $this->historicalSlipsCount,
            'result_distribution' => $this->resultDistribution,
            'historical_slips_preview' => $this->historicalSlipModels->map(function ($s) {
                return [
                    'id' => $s->id,
                    'slip_id' => $s->slip_id,
                    'result' => $s->result,
                    'payout' => (float) $s->payout,
                    'performance_score' => (float) $s->performance_score,
                ];
            })->values()->toArray(),
            'errors' => $this->errors
        ];
    }
}