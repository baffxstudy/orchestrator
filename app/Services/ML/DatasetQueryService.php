<?php
namespace App\Services\ML;

use App\Models\HistoricalSlip;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class DatasetQueryService
{
    private const MIN_LEGS = 1;
    private const MAX_LEGS = 50;

    /**
     * Fetch eligible historical slips with legs for training.
     *
     * All filtering that can be pushed to the DB is done here.
     * Leg-count filtering stays in-memory because it requires the
     * loaded relationship count.
     */
    public function fetchEligibleSlips(array $filters): Collection
    {
        Log::info('[DATASET QUERY] Fetching slips with filters', $filters);

        $query = HistoricalSlip::with(['legs'])
            ->whereHas('legs')            // Must have at least one leg
            ->whereNotNull('result')      // Must be resolved
            ->whereNotNull('settled_at'); // Must be settled

        // ── date range ────────────────────────────────────────────
        if (! empty($filters['start_date'])) {
            $query->whereDate('settled_at', '>=', Carbon::parse($filters['start_date']));
        }

        if (! empty($filters['end_date'])) {
            $query->whereDate('settled_at', '<=', Carbon::parse($filters['end_date']));
        }

        // ── void exclusion ────────────────────────────────────────
        if ($filters['exclude_void_slips'] ?? false) {
            $query->where('result', '!=', 'void');
        }

        // ── strategy filter ───────────────────────────────────────
        // Strategy is stored in its own column (balanced / maxwin /
        // compound).  variation_type is the human label produced by
        // the engine (conservative / balanced / aggressive) — a
        // different axis entirely.
        if (! empty($filters['strategy'])) {
            $query->where('strategy', $filters['strategy']);
        }

        // ── risk level filter ─────────────────────────────────────
        if (! empty($filters['risk_level'])) {
            $query->where('risk_level', $filters['risk_level']);
        }

        // ── execute + in-memory leg-count filter ──────────────────
        $slips = $query->get();

        $slips = $slips->filter(function ($slip) use ($filters) {
            $legCount = $slip->legs->count();

            // Hard bounds — anything outside is structurally invalid
            if ($legCount < self::MIN_LEGS || $legCount > self::MAX_LEGS) {
                return false;
            }

            // Caller-specified bounds (default to the hard bounds)
            $minLegs = $filters['min_legs'] ?? self::MIN_LEGS;
            $maxLegs = $filters['max_legs'] ?? self::MAX_LEGS;

            return $legCount >= $minLegs && $legCount <= $maxLegs;
        });

        // ── minimum result set check ──────────────────────────────
        $minSlipCount = $filters['min_slip_count'] ?? 1;
        if ($slips->count() < $minSlipCount) {
            return collect();
        }

        Log::info('[DATASET QUERY] Slips fetched successfully', [
            'total_fetched'   => $slips->count(),
            'filters_applied' => $filters,
        ]);

        return $slips;
    }
}