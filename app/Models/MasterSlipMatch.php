<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MasterSlipMatch extends Model
{
    protected $casts = [
        'match_data' => 'array',
        // other casts here...
    ];

    /**
     * Get the market attribute from the match_data JSON.
     */
    public function getMarketAttribute()
    {
        return $this->match_data['market'] ?? null;
    }
}