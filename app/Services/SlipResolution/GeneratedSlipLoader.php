<?php

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlip;
use Illuminate\Support\Collection;

class GeneratedSlipLoader
{
    /**
     * Load generated slips for a master slip with eager loaded legs.
     *
     * @param int $masterSlipId
     * @return Collection|GeneratedSlip[]
     */
    public function loadForMasterSlip(int $masterSlipId)
    {
        return GeneratedSlip::with(['legs'])->where('master_slip_id', $masterSlipId)->get();
    }
}