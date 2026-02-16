<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('optimized_slips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_slip_id')->constrained()->onDelete('cascade');

            // Phase 2 specific fields
            $table->string('slip_id')->unique();
            $table->decimal('total_odds', 10, 2);
            $table->decimal('confidence_score', 3, 2);
            $table->string('risk_category'); // Mixed, Balanced, Aggressive, Conservative
            $table->decimal('diversity_score', 3, 2);
            $table->string('coverage_role'); // core, hedge, speculative
            $table->decimal('stake', 10, 2);
            $table->decimal('possible_return', 10, 2);
            $table->json('metadata')->nullable(); // Store any additional Phase 2 data

            // Timestamps
            $table->timestamps();

            // Indexes
            $table->index('master_slip_id');
            $table->index('risk_category');
            $table->index('coverage_role');
        });

        Schema::create('optimized_slip_legs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('optimized_slip_id')->constrained()->onDelete('cascade');

            // Leg data
            $table->string('match_id');
            $table->string('market');
            $table->string('selection');
            $table->decimal('odds', 10, 2);
            $table->boolean('is_fallback')->default(false);

            // Timestamps
            $table->timestamps();

            // Indexes
            $table->index('optimized_slip_id');
            $table->index('match_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('optimized_slip_legs');
        Schema::dropIfExists('optimized_slips');
    }
};
