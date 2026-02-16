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
        Schema::table('optimized_slips', function (Blueprint $table) {
            //
            $table->decimal('true_risk_score', 3, 2)->default(0.5)->after('risk_category');
            $table->string('original_risk_level', 50)->default('Medium')->after('true_risk_score');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('optimized_slips', function (Blueprint $table) {
            //
        });
    }
};
