<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MarketAnalysis extends Model
{
    use HasFactory;

    protected $table = 'market_analysis';

    protected $fillable = [
        'market_type',
        'total_bets',
        'wins',
        'losses',
        'average_odds',
        'success_rate',
        'average_confidence',
        'best_odds_range',
        'worst_odds_range',
        'last_updated',
    ];

    protected $casts = [
        'average_odds' => 'float',
        'success_rate' => 'float',
        'average_confidence' => 'float',
        'last_updated' => 'datetime',
    ];
}