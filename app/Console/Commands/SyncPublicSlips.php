<?php
namespace App\Console\Commands;

use App\Models\MasterSlip;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SyncPublicSlips extends Command
{
    protected $signature   = 'slips:sync-public {masterSlipId?}';
    protected $description = 'Sync MasterSlips + GeneratedSlips to public Mongo API';

    public function handle()
    {
            $query = MasterSlip::query()->with([
                'generatedSlips.legs.match',
                'optimizedSlips',
                'masterslipMatches'
            ]);

        if ($this->argument('masterSlipId')) {
            $query->where('id', $this->argument('masterSlipId'));
        }

        $masterSlips = $query->get();

        if ($masterSlips->isEmpty()) {
            $this->warn('No master slips found.');
            return Command::SUCCESS;
        }

        foreach ($masterSlips as $masterSlip) {
            try {
                $payload = [
                    'master_slip'     => [
                        'id'                       => $masterSlip->id,
                        'user_id'                  => $masterSlip->user_id,
                        'stake'                    => $masterSlip->stake,
                        'currency'                 => $masterSlip->currency,
                        'status'                   => $masterSlip->status,
                        'engine_status'            => $masterSlip->engine_status,
                        'analysis_quality'         => $masterSlip->analysis_quality,
                        'name'                     => $masterSlip->name,
                        'notes'                    => $masterSlip->notes,
                        'total_odds'               => $masterSlip->total_odds,
                        'estimated_payout'         => $masterSlip->estimated_payout,
                        'alternative_slips_count'  => $masterSlip->alternative_slips_count,
                        'best_alternative_slip_id' => $masterSlip->best_alternative_slip_id,
                        'bankroll'                 => $masterSlip->bankroll,
                        'phase_two_status'         => $masterSlip->phase_two_status,
                        'slip_data'                => $masterSlip->slip_data,
                        'processing_started_at'    => $masterSlip->processing_started_at,
                        'processing_completed_at'  => $masterSlip->processing_completed_at,
                        'created_at'               => $masterSlip->created_at,
                        'updated_at'               => $masterSlip->updated_at,
                    ],

                'generated_slips' => $masterSlip->generatedSlips->map(function ($slip) {
                    return [
                        'id'               => $slip->id,
                        'master_slip_id'   => $slip->master_slip_id,
                        'stake'            => $slip->stake,
                        'total_odds'       => $slip->total_odds,
                        'confidence_score' => $slip->confidence_score,
                        'estimated_payout' => $slip->estimated_payout,
                        'created_at'       => $slip->created_at,

                        // ✅ ADD THIS
                        'legs' => $slip->legs->map(function ($leg) {
                            return [
                                'id'         => $leg->id,
                                'match_id'   => $leg->match_id,
                                'market'     => $leg->market,
                                'selection'  => $leg->selection,
                                'odds'       => $leg->odds,
                                'match'      => [
                                    'home_team' => optional($leg->match)->home_team,
                                    'away_team' => optional($leg->match)->away_team,
                                ],
                            ];
                        })->values(),
                    ];
                }),


                    'optimized_slips' => $masterSlip->optimizedSlips->map(fn($slip) => [
                        'id'               => $slip->id,
                        'master_slip_id'   => $slip->master_slip_id,
                        'stake'            => $slip->stake ?? null,
                        'total_odds'       => $slip->total_odds ?? null,
                        'confidence_score' => $slip->confidence_score ?? null,
                        'estimated_payout' => $slip->estimated_payout ?? null,
                        'created_at'       => $slip->created_at,
                        'updated_at'       => $slip->updated_at,
                    ]),

                    'matches'         => $masterSlip->masterslipMatches->map(fn($m) => [
                        'id'             => $m->id,
                        'master_slip_id' => $m->master_slip_id,
                        'match_id'       => $m->match_id,
                        'market'         => $m->market,
                        'selection'      => $m->selection,
                        'odds'           => $m->odds,
                        'match_data'     => $m->match_data,
                        'created_at'     => $m->created_at,
                        'updated_at'     => $m->updated_at,
                    ]),
                ];

                $response = Http::timeout(300)
                    ->post(config('services.public_api.url') . '/api/sync-slips', $payload);

                if ($response->failed()) {
                    $this->error("❌ Failed syncing master slip {$masterSlip->id}");
                } else {
                    $this->info("✅ Synced master slip {$masterSlip->id}");
                }

            } catch (\Throwable $e) {
                $this->error("🔥 Error syncing {$masterSlip->id}: {$e->getMessage()}");
            }
        }

        return Command::SUCCESS;
    }
}
