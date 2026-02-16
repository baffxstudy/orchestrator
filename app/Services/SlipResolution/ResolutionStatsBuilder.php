<?php

namespace App\Services\SlipResolution;

use Illuminate\Support\Collection;

class ResolutionStatsBuilder
{
    /**
     * Build resolution summary from created historical slips collection
     */
    public function build(Collection $historicalSlips): array
    {
        $total = $historicalSlips->count();
        $won = $historicalSlips->where('result', 'won')->count();
        $lost = $historicalSlips->where('result', 'lost')->count();
        $void = $historicalSlips->where('result', 'void')->count();
        $error = $historicalSlips->where('result', 'error')->count();

        $totalStaked = $historicalSlips->sum('stake');
        $totalPayout = $historicalSlips->sum('payout');
        $profit = $totalPayout - $totalStaked;
        $roi = $totalStaked > 0 ? round(($profit / $totalStaked) * 100, 2) : 0.0;

        return [
            'summary' => [
                'total_slips' => $total,
                'won_slips' => $won,
                'lost_slips' => $lost,
                'void_slips' => $void,
                'error_slips' => $error,
                'total_staked' => (float) $totalStaked,
                'total_payout' => (float) $totalPayout,
                'total_profit' => (float) $profit,
                'roi_percent' => $roi,
                'win_rate' => $total > 0 ? round(($won / $total) * 100, 2) : 0.0,
            ]
        ];
    }
}