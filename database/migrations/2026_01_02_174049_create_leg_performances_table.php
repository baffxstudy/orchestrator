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
        Schema::create('leg_performances', function (Blueprint $table) {
            $table->id();

            // Foreign keys
            $table->foreignId('historical_slip_id')->constrained('historical_slips')->onDelete('cascade');
            $table->foreignId('match_id')->nullable()->constrained('matches')->onDelete('set null');

            // Leg identification
            $table->string('leg_identifier', 100)->nullable()->comment('Original leg ID if available');
            $table->unsignedTinyInteger('leg_position')->default(0)->comment('Position in slip (1st, 2nd, etc.)');

            // Bet details
            $table->string('market', 100);
            $table->string('selection', 100);
            $table->decimal('odds', 8, 2);
            $table->decimal('implied_probability', 5, 4)->nullable()->comment('1 / odds');

            // Result data
            $table->enum('result', ['won', 'lost', 'void', 'pending'])->default('pending');
            $table->decimal('payout_multiplier', 8, 2)->default(0)->comment('Actual multiplier (0 for loss, odds for win)');

            // Match outcome data
            $table->integer('home_goals')->nullable();
            $table->integer('away_goals')->nullable();
            $table->integer('halftime_home_goals')->nullable();
            $table->integer('halftime_away_goals')->nullable();
            $table->json('match_metadata')->nullable()->comment('Additional match data');

            // Performance metrics
            $table->decimal('performance_score', 5, 2)->default(0)->comment('Individual leg performance rating');
            $table->decimal('value_score', 5, 2)->nullable()->comment('Odds value vs probability');
            $table->boolean('was_correct_pick')->nullable()->comment('Was this the statistically best pick?');

            // Market-specific evaluation
            $table->decimal('handicap_value', 5, 2)->nullable()->comment('For Asian handicap markets');
            $table->decimal('over_under_line', 5, 2)->nullable()->comment('For over/under markets');
            $table->string('score_prediction', 10)->nullable()->comment('For correct score markets');

            // Analysis data
            $table->json('evaluation_data')->nullable()->comment('JSON: How leg was evaluated');
            $table->json('comparison_data')->nullable()->comment('JSON: Comparison with other selections');
            $table->text('performance_notes')->nullable();

            // Confidence and prediction data
            $table->decimal('pre_match_confidence', 5, 4)->nullable()->comment('Confidence score for this leg');
            $table->decimal('actual_probability', 5, 4)->nullable()->comment('Actual outcome probability');
            $table->boolean('was_overvalued')->nullable()->comment('Odds > actual probability');
            $table->boolean('was_undervalued')->nullable()->comment('Odds < actual probability');

            // Relationship to other legs
            $table->foreignId('correlated_leg_id')->nullable()->constrained('leg_performances')->onDelete('set null');
            $table->decimal('correlation_strength', 5, 4)->nullable()->comment('Correlation with another leg');

            // Timestamps
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('evaluated_at')->nullable();

            // Indexes for performance and queries
            $table->index(['historical_slip_id', 'result']);
            $table->index(['market', 'result']);
            $table->index(['market', 'selection', 'result']);
            $table->index(['odds', 'result']);
            $table->index(['result', 'settled_at']);
            $table->index('performance_score');
            $table->index('was_correct_pick');

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leg_performances');
    }
};