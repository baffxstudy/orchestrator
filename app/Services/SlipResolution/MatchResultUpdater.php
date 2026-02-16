<?php

namespace App\Services\SlipResolution;

use App\Models\MatchModel;
use Illuminate\Support\Facades\Log;

class MatchResultUpdater
{
    /**
     * Apply results to matches. $matchResults expected as associative array keyed by match id.
     * Example: [ "123" => ['home_goals' => 1, 'away_goals' => 2, ...], ... ]
     */
    public function updateBatch(array $matchResults): void
    {
        foreach ($matchResults as $matchId => $payload) {
            $match = MatchModel::find($matchId);
            if (!$match) {
                Log::warning('[MATCH NOT FOUND] Skipping update for missing match', ['match_id' => $matchId]);
                continue;
            }

            $updateData = [
                'home_goals' => (int) ($payload['home_goals'] ?? $match->home_goals),
                'away_goals' => (int) ($payload['away_goals'] ?? $match->away_goals),
                'status' => 'finished',
                'is_completed' => true,
            ];

            if (array_key_exists('halftime_home_goals', $payload)) {
                $updateData['halftime_home_goals'] = $payload['halftime_home_goals'] !== '' ? (int) $payload['halftime_home_goals'] : null;
            }

            if (array_key_exists('halftime_away_goals', $payload)) {
                $updateData['halftime_away_goals'] = $payload['halftime_away_goals'] !== '' ? (int) $payload['halftime_away_goals'] : null;
            }

            $match->update($updateData);

            \Log::info('[MATCH UPDATED]', ['match_id' => $matchId, 'update' => $updateData]);
        }
    }
}