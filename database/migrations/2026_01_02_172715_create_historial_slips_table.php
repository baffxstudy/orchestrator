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
        Schema::create('historial_slips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_slip_id')->constrained()->onDelete('cascade');
            $table->string('slip_id'); // SLIP_001, etc.
            $table->json('legs'); // Store all leg data
            $table->float('total_odds');
            $table->float('confidence_score');
            $table->string('risk_level');
            $table->string('variation_type');
            $table->float('stake');
            $table->enum('result', ['won', 'lost', 'pending', 'void'])->default('pending');
            $table->float('payout')->nullable();
            $table->json('market_analysis')->nullable(); // Store which markets succeeded/failed
            $table->timestamps();
            $table->index(['risk_level', 'result']);
            $table->index(['variation_type', 'result']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('historial_slips');
    }
};
