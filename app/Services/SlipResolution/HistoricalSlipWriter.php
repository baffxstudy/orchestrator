<?php

namespace App\Services\SlipResolution;

use App\Models\HistoricalSlip;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class HistoricalSlipWriter
{
    /**
     * Bulk-insert historical slips and return mapping of generated_slip_id => HistoricalSlip model
     *
     * @param array $resolvedPayloads Array of resolved slip payloads produced by SlipResolver::resolveAll
     * @return Collection Map of generated slip id => HistoricalSlip model
     */
    public function write(array $resolvedPayloads): Collection
    {
        $created = collect();

        foreach ($resolvedPayloads as $payload) {
            $generatedSlip = $payload['generated_slip'];
            $attrs = $payload['historical'];

            // Create Eloquent record
            $historical = HistoricalSlip::create($attrs);

            // Note: We do not store legacy_legs JSON; leg performances saved separately
            $created->put($generatedSlip->id, $historical);
        }

        return $created;
    }
}