<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HistoricalSlip extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'historical_slips';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'master_slip_id',
        'slip_id',
        'legacy_legs',
        'total_odds',
        'confidence_score',
        'risk_level',
        'variation_type',
        'stake',
        'result',
        'payout',
        'market_analysis',
        'settled_at',
        'performance_score',
        'match_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'total_odds' => 'float',
        'confidence_score' => 'float',
        'stake' => 'float',
        'payout' => 'float',
        'market_analysis' => 'array', // JSON analysis data
        'performance_score' => 'float',
        'settled_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * The attributes that should be appended.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profit_loss',
        'roi_percentage',
        'is_winning_slip',
        'legs_count',
    ];

    /**
     * Get the master slip that this historical slip belongs to.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function masterSlip(): BelongsTo
    {
        return $this->belongsTo(MasterSlip::class);
    }

    public function legs()
    {
        return $this->hasMany(LegPerformance::class, 'historical_slip_id');
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(MatchModel::class, 'match_id');

    }
    /**
     * Get the individual leg performances for this slip.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function legPerformances(): HasMany
    {
        return $this->hasMany(LegPerformance::class, 'historical_slip_id');
    }

    /**
     * Get the market analysis for this slip.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function marketAnalyses(): HasMany
    {
        return $this->hasThrough(MarketAnalysis::class, LegPerformance::class);
    }

    /**
     * Scope a query to only include winning slips.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWinning($query)
    {
        return $query->where('result', 'won');
    }

    /**
     * Scope a query to only include losing slips.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeLosing($query)
    {
        return $query->where('result', 'lost');
    }

    /**
     * Scope a query to only include settled slips.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSettled($query)
    {
        return $query->whereNotNull('settled_at');
    }

    /**
     * Scope a query by risk level.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $riskLevel
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeByRiskLevel($query, $riskLevel)
    {
        return $query->where('risk_level', $riskLevel);
    }

    /**
     * Scope a query by variation type.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $variationType
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeByVariationType($query, $variationType)
    {
        return $query->where('variation_type', $variationType);
    }

    /**
     * Calculate the profit/loss for this slip.
     *
     * @return float
     */
    public function getProfitLossAttribute(): float
    {
        if ($this->result === 'won' && $this->payout) {
            return $this->payout - $this->stake;
        } elseif ($this->result === 'lost') {
            return -$this->stake;
        }

        return 0.0;
    }

    /**
     * Calculate the ROI percentage for this slip.
     *
     * @return float
     */
    public function getRoiPercentageAttribute(): float
    {
        if ($this->stake > 0) {
            return ($this->profit_loss / $this->stake) * 100;
        }

        return 0.0;
    }

    /**
     * Check if this is a winning slip.
     *
     * @return bool
     */
    public function getIsWinningSlipAttribute(): bool
    {
        return $this->result === 'won';
    }

    /**
     * Get the number of legs in this slip.
     *
     * @return int
     */
    public function getLegsCountAttribute(): int
    {
        return is_array($this->legs) ? count($this->legs) : 0;
    }

    /**
     * Get the total potential payout for this slip.
     *
     * @return float
     */
    public function getPotentialPayoutAttribute(): float
    {
        return $this->stake * $this->total_odds;
    }

    /**
     * Calculate the performance score for this slip.
     * Higher score = better performance
     *
     * @return float
     */
    public function calculatePerformanceScore(): float
    {
        $score = 0.0;

        // Base score from result
        if ($this->result === 'won') {
            $score += 50.0;
            // Bonus for higher ROI
            $score += min(30.0, $this->roi_percentage);
        } elseif ($this->result === 'lost') {
            $score += 10.0;
            // Penalty for high confidence but loss
            if ($this->confidence_score > 0.7) {
                $score -= 20.0;
            }
        }

        // Confidence accuracy bonus/penalty
        if ($this->result === 'won' && $this->confidence_score > 0.6) {
            $score += 10.0; // Good prediction
        } elseif ($this->result === 'lost' && $this->confidence_score > 0.6) {
            $score -= 15.0; // Overconfident but wrong
        }

        // Risk level adjustment
        if ($this->risk_level === 'low' && $this->result === 'won') {
            $score += 5.0; // Conservative win
        } elseif ($this->risk_level === 'high' && $this->result === 'won') {
            $score += 20.0; // Risky win (higher reward)
        }

        return max(0.0, $score);
    }

    /**
     * Analyze individual leg performance.
     *
     * @return array
     */
    public function analyzeLegPerformance(): array
    {
        $analysis = [
            'successful_legs' => 0,
            'failed_legs' => 0,
            'market_performance' => [],
            'average_odds' => 0.0,
        ];

        if (!is_array($this->legs)) {
            return $analysis;
        }

        $totalOdds = 0.0;
        $marketCounts = [];

        foreach ($this->legs as $leg) {
            $market = $leg['market'] ?? 'Unknown';
            $odds = $leg['odds'] ?? 1.0;

            $totalOdds += $odds;
            $marketCounts[$market] = ($marketCounts[$market] ?? 0) + 1;

            // Track market performance
            if (!isset($analysis['market_performance'][$market])) {
                $analysis['market_performance'][$market] = [
                    'count' => 0,
                    'total_odds' => 0.0,
                    'average_odds' => 0.0,
                ];
            }

            $analysis['market_performance'][$market]['count']++;
            $analysis['market_performance'][$market]['total_odds'] += $odds;
        }

        // Calculate averages
        $analysis['average_odds'] = count($this->legs) > 0 ? $totalOdds / count($this->legs) : 0.0;

        foreach ($analysis['market_performance'] as $market => $data) {
            $analysis['market_performance'][$market]['average_odds'] =
                $data['count'] > 0 ? $data['total_odds'] / $data['count'] : 0.0;
        }

        // Determine successful/failed legs based on slip result
        if ($this->result === 'won') {
            $analysis['successful_legs'] = count($this->legs);
        } elseif ($this->result === 'lost') {
            $analysis['failed_legs'] = count($this->legs);
        }

        return $analysis;
    }

    /**
     * Mark slip as settled with result.
     *
     * @param string $result
     * @param float|null $payout
     * @return bool
     */
    public function settle(string $result, ?float $payout = null): bool
    {
        $this->result = $result;
        $this->payout = $payout;
        $this->settled_at = now();
        $this->performance_score = $this->calculatePerformanceScore();

        // Analyze market performance
        $this->market_analysis = $this->analyzeLegPerformance();

        return $this->save();
    }

    /**
     * Get statistics for similar slips.
     *
     * @return array
     */
    public function getSimilarSlipsStats(): array
    {
        return self::query()
            ->where('risk_level', $this->risk_level)
            ->where('variation_type', $this->variation_type)
            ->where('legs_count', $this->legs_count)
            ->settled()
            ->selectRaw('
                COUNT(*) as total_slips,
                SUM(CASE WHEN result = "won" THEN 1 ELSE 0 END) as wins,
                SUM(CASE WHEN result = "lost" THEN 1 ELSE 0 END) as losses,
                AVG(confidence_score) as avg_confidence,
                AVG(total_odds) as avg_odds,
                AVG(roi_percentage) as avg_roi
            ')
            ->first()
            ->toArray();
    }
}