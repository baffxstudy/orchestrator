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
        Schema::table('master_slips', function (Blueprint $table) {
            //
                  $table->string('phase_two_status')->nullable();
                  $table->string('phase_two_error')->nullable();
                  $table->timestamp('phase_two_failed_at')->nullable();
                  $table->json('phase_two_metrics')->nullable();
                  $table->float('bankroll')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('master_slips', function (Blueprint $table) {
            //
        });
    }
};
