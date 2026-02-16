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
        //
            Schema::table('matches', function (Blueprint $table) {
        if (!Schema::hasColumn('matches', 'halftime_home_goals')) {
                $table->integer('halftime_home_goals')->nullable();
        }

        if (!Schema::hasColumn('matches', 'halftime_away_goals')) {
            $table->integer('halftime_away_goals')->nullable()->after('halftime_home_goals');
        }
            $table->boolean('is_completed')->default(false);
            // Add index for performance
            $table->index(['is_completed']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['is_completed', 'halftime_home_goals', 'halftime_away_goals']);
        });
    }
};
