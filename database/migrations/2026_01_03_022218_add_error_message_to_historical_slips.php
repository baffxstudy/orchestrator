<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class FixHistoricalSlipsTable extends Migration
{
    public function up()
    {
        // First, check if table exists with wrong name
        if (Schema::hasTable('historial_slips') && !Schema::hasTable('historical_slips')) {
            Schema::rename('historial_slips', 'historical_slips');
        }

        // Ensure we're working with the correct table
        Schema::table('historical_slips', function (Blueprint $table) {
            // Add missing columns
            if (!Schema::hasColumn('historical_slips', 'performance_score')) {
                $table->decimal('performance_score', 8, 2)->nullable()->after('payout');
            }

            if (!Schema::hasColumn('historical_slips', 'settled_at')) {
                $table->timestamp('settled_at')->nullable()->after('performance_score');

                // Ensure JSON columns exist
                if (!Schema::hasColumn('historical_slips', 'legs')) {
                    $table->json('legs')->nullable();
                }
            }

            if (!Schema::hasColumn('historical_slips', 'error_message')) {
                $table->text('error_message')->nullable()->after('settled_at');
            }

        

            if (!Schema::hasColumn('historical_slips', 'market_analysis')) {
                $table->json('market_analysis')->nullable();
            }

            // Add indexes
            $table->index('master_slip_id');
            $table->index('result');
            $table->index('settled_at');
        });
    }

    public function down()
    {
        Schema::table('historical_slips', function (Blueprint $table) {
            $table->dropColumn(['performance_score', 'settled_at', 'error_message']);
        });
    }
}