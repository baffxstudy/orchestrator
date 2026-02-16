<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// hasmany
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterSlip extends Model
{
    //
    use HasFactory;

    protected $table = 'master_slips';

    public const STATUS_PENDING           = 'pending';
    public const STATUS_DRAFT             = 'draft';
    public const STATUS_PROCESSING        = 'processing';
    public const STATUS_COMPLETED         = 'completed';
    public const STATUS_FAILED            = 'failed';
    public const STATUS_ENGINE_SENT       = 'engine_sent';
    public const STATUS_ENGINE_COMPLETED  = 'engine_completed';

    protected $fillable = [
        'user_id',
        'stake',
        'currency',
        'slip_data',
        'status',
        'engine_status',
        'analysis_quality',
        'notes',
        'name',

        'total_odds',
        'estimated_payout',
        'alternative_slips_count',
        'best_alternative_slip_id',
        'processing_started_at',
        'processing_completed_at',
        'phase_two_metrics',
        'bankroll',
        'phase_two_status',
        'phase_two_error',
        'phase_two_failed_at',
    ];

    protected $casts = [
        'slip_data' => 'array',
        'processing_started_at' => 'datetime',
        'processing_completed_at' => 'datetime',
        'stake' => 'decimal:2',
        'total_odds' => 'decimal:2',
        'estimated_payout' => 'decimal:2',
        'phase_two_metrics' => 'array',
        'bankroll' => 'float',

    ];

    protected $attributes = [
        'phase_two_status' => 'pending',
    ];

    // Relationships
    public function selections()
    {
        return $this->hasMany(MasterSlipSelection::class, 'master_slip_id', 'id');
    }

    public function optimizedSlips(): HasMany
    {
        return $this->hasMany(OptimizedSlip::class);
    }

    public function slips()
    {
        return $this->hasMany(AlternativeSlip::class, 'master_slip_id', 'id');
    }

 
    public function generatedSlips()
    {
        return $this->hasMany(GeneratedSlip::class, 'master_slip_id', 'id');
    }

    // Add user relationship if needed
    public function user()
    {
        return $this->belongsTo(User::class);
    }

       // ====================================================================
    // ADD THIS RELATIONSHIP - This is what your job is looking for
    // ====================================================================
    
    /**
     * Get all slip matches (pivot records) for this master slip
     */
    public function slipMatches(): HasMany
    {
        return $this->hasMany(MasterSlipMatch::class, 'master_slip_id', 'id');
    }

    public function masterslipMatches(): HasMany
    {
        return $this->hasMany(MasterSlipMatch::class, 'master_slip_id', 'id');
    }


    // ====================================================================
    // ALSO ADD THIS if you need to access the actual Match models
    // ====================================================================
    
    

    public function matches()
    {
        return $this->belongsToMany(MatchModel::class, 'master_slip_matches', 'master_slip_id', 'match_id')
            ->using(MasterSlipMatch::class)
            ->withPivot('id', 'market', 'selection', 'odds', 'match_data', 'created_at', 'updated_at')
            ->withTimestamps();
    }

    // Best slip relationship
    public function bestSlip()
    {
        return $this->belongsTo(AlternativeSlip::class, 'best_alternative_slip_id', 'id');
    }

    public function canTriggerPhaseTwo(): bool
    {
        return $this->phase_two_status === 'pending'
            && $this->generatedSlips()->count() > 0;
            // && $this->status === 'processed'; // Phase 1 completed
    }
}
