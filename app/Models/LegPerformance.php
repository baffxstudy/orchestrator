<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegPerformance extends Model
{
    use HasFactory;

    protected $fillable = [
        'historical_slip_id',
        'match_id',
        'market',
        'selection',
        'odds',
        'result', // 'won', 'lost', 'void'
        'payout_multiplier',
        'performance_notes',
    ];

    protected $casts = [
        'odds' => 'float',
        'payout_multiplier' => 'float',
    ];

    public function historicalSlip(): BelongsTo
    {
        return $this->belongsTo(HistoricalSlip::class, 'historical_slip_id');
    }
    public function match(): BelongsTo
    {
        return $this->belongsTo(MatchModel::class, 'match_id');
    }

    
}