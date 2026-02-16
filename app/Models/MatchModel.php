<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MatchModel extends Model
{
    use HasFactory;

    protected $table = 'matches';

    /**
     * ------------------------------------------------------------------
     * Mass Assignment
     * ------------------------------------------------------------------
     */
    protected $fillable = [
        // Core identity
        'home_team',
        'away_team',
        'league',
        'competition',
        'match_date',
        'match_time',
        'venue',
        'referee',
        'weather_conditions',

        // Teams
        'home_team_id',
        'away_team_id',

        // Status & results
        'status',
        'home_goals',
        'away_goals',
        'halftime_home_goals',
        'halftime_away_goals',
        'is_completed',

        // Legacy compatibility (optional but preserved)
        'home_score',
        'away_score',

        // Meta
        'notes',
        'importance',
        'tv_coverage',
        'predicted_attendance',
        'prediction_ready',
        'for_ml_training',

        // Forms / ML blobs
        'home_form',
        'away_form',
        'head_to_head',
        'prediction_data',

        // Analysis lifecycle
        'analysis_status',
        'analysis_started_at',
        'analysis_completed_at',
        'analysis_failed_at',
        'analysis_error',

        // Timestamps
        'created_at',
        'updated_at',
    ];

    /**
     * ------------------------------------------------------------------
     * Casting
     * ------------------------------------------------------------------
     */
    protected $casts = [
        'match_date' => 'date',
        'match_time' => 'datetime:H:i:s',

        'home_goals' => 'integer',
        'away_goals' => 'integer',
        'halftime_home_goals' => 'integer',
        'halftime_away_goals' => 'integer',

        'home_score' => 'integer',
        'away_score' => 'integer',

        'predicted_attendance' => 'integer',

        'prediction_ready' => 'boolean',
        'for_ml_training' => 'boolean',
        'is_completed' => 'boolean',

        'home_form' => 'array',
        'away_form' => 'array',
        'head_to_head' => 'array',
        'prediction_data' => 'array',

        'analysis_started_at' => 'datetime',
        'analysis_completed_at' => 'datetime',
        'analysis_failed_at' => 'datetime',

        'status' => 'string',
    ];

    /**
     * ------------------------------------------------------------------
     * Relationships
     * ------------------------------------------------------------------
     */

    public function markets()
    {
        return $this->belongsToMany(
            Market::class,
            'match_markets',
            'match_id',
            'market_id'
        )
            ->withPivot('odds', 'market_data', 'is_active')
            ->withTimestamps();
    }

    public function headToHead()
    {
        return $this->hasOne(Head_To_Head::class, 'match_id');
    }

    public function teamForms()
    {
        return $this->hasMany(Team_Form::class, 'match_id');
    }

    public function matchMarkets()
    {
        return $this->hasMany(MatchMarket::class, 'match_id');
    }

    public function predictions()
    {
        return $this->hasMany(Prediction::class, 'match_id');
    }

    public function historicalResults()
    {
        return $this->hasMany(HistoricalResults::class, 'match_id');
    }

    /**
     * ------------------------------------------------------------------
     * Team Relationships
     * ------------------------------------------------------------------
     */

    public function homeTeam()
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam()
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    /**
     * ------------------------------------------------------------------
     * Slip Relationships
     * ------------------------------------------------------------------
     */

    public function masterSlips()
    {
        return $this->belongsToMany(
            MasterSlip::class,
            'master_slip_matches',
            'match_id',
            'master_slip_id'
        )
            ->using(MasterSlipMatch::class)
            ->withPivot('id', 'market', 'selection', 'odds', 'match_data', 'created_at', 'updated_at')
            ->withTimestamps();
    }

    public function slipMatches()
    {
        return $this->hasMany(MasterSlipMatch::class, 'match_id');
    }

    public function masterSlipMatches()
    {
        return $this->hasMany(MasterSlipMatch::class, 'master_slip_id', 'id');
    }
}
