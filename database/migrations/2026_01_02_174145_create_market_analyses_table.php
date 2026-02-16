<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('market_analysis', function (Blueprint $table) {
            $table->id();

            // Market identification
            $table->string('market_type', 100);
            $table->string('selection_pattern', 200)->nullable();

            // Performance statistics
            $table->unsignedInteger('total_bets')->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('voids')->default(0);

            // Statistical metrics
            $table->decimal('success_rate', 5, 4)->default(0)->comment('wins / total_bets');
            $table->decimal('average_odds', 8, 2)->default(0);
            $table->decimal('average_confidence', 5, 4)->default(0)->comment('Average confidence score from slips');
            $table->decimal('average_stake', 10, 2)->default(0);

            // Profit/Loss metrics
            $table->decimal('total_stake', 12, 2)->default(0);
            $table->decimal('total_payout', 12, 2)->default(0);
            $table->decimal('total_profit_loss', 12, 2)->default(0);
            $table->decimal('roi_percentage', 8, 2)->default(0)->comment('(total_profit_loss / total_stake) * 100');

            // Odds range analysis
            $table->json('odds_distribution')->nullable()->comment('JSON: {"low": count, "medium": count, "high": count}');
            $table->string('best_odds_range', 50)->nullable();
            $table->string('worst_odds_range', 50)->nullable();

            // Risk analysis
            $table->json('risk_distribution')->nullable()->comment('JSON: {"low": success_rate, "medium": success_rate, "high": success_rate}');
            $table->string('optimal_risk_level', 20)->nullable();

            // Time-based analysis
            $table->json('trend_data')->nullable()->comment('JSON: Monthly success rate trends');
            $table->date('analysis_period_start')->nullable();
            $table->date('analysis_period_end')->nullable();

            // Confidence analysis
            $table->decimal('confidence_correlation', 5, 4)->nullable()->comment('Correlation between confidence and success');
            $table->boolean('is_confidence_predictive')->default(false);

            // Recommendation flags
            $table->boolean('recommend_include')->default(true);
            $table->boolean('recommend_avoid')->default(false);
            $table->string('recommendation_reason', 255)->nullable();

            // Metadata
            $table->unsignedInteger('sample_size')->default(0);
            $table->decimal('statistical_significance', 5, 4)->default(0)->comment('How reliable are these stats');
            $table->date('last_updated');

            // Indexes for performance
            $table->index(['market_type', 'success_rate']);
            $table->index(['market_type', 'recommend_include']);
            $table->index(['market_type', 'recommend_avoid']);
            $table->index(['success_rate', 'sample_size']);
            $table->index('last_updated');

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('market_analyses');
    }
};