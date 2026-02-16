<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
   public function up(): void
    {
        Schema::table('master_slips', function (Blueprint $table) {

            // Outcome Distribution Columns
            // Unsigned integers starting at 0 to match the $distribution array logic
            $table->unsignedInteger('total_won_slips')->default(0);
            $table->unsignedInteger('total_lost_slips')->default(0)->after('total_won_slips');
            $table->unsignedInteger('total_void_slips')->default(0)->after('total_lost_slips');
            $table->unsignedInteger('total_error_slips')->default(0)->after('total_void_slips');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('master_slips', function (Blueprint $table) {
            $table->dropColumn([
      
                'total_won_slips',
                'total_lost_slips',
                'total_void_slips',
                'total_error_slips'
            ]);
        });
    }
};
