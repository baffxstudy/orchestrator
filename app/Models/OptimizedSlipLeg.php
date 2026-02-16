<?php
// app/Models/OptimizedSlipLeg.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OptimizedSlipLeg extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'optimized_slip_legs';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'optimized_slip_id',
        'match_id',
        'market',
        'selection',
        'odds',
        'is_fallback',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'odds' => 'decimal:2',
        'is_fallback' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the optimized slip that owns this leg.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function optimizedSlip(): BelongsTo
    {
        return $this->belongsTo(OptimizedSlip::class);
    }

    /**
     * Check if this leg has high odds.
     *
     * @return bool
     */
    public function isHighOdds(): bool
    {
        return $this->odds >= 2.5;
    }

    /**
     * Get the selection type.
     *
     * @return string
     */
    public function getSelectionType(): string
    {
        $selection = strtolower($this->selection);
        
        if (str_contains($selection, 'home')) return 'home';
        if (str_contains($selection, 'away')) return 'away';
        if (str_contains($selection, 'draw')) return 'draw';
        if (str_contains($selection, 'over')) return 'over';
        if (str_contains($selection, 'under')) return 'under';
        
        return 'other';
    }
}