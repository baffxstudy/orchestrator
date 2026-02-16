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
        Schema::create("master_slips", function (Blueprint $table) {
            //timestampt resolvedAt
            $table->timestamp("resolvedAt")->nullable();
            $table->enum('resolution_state', ['unresolved', 'resolved', 'resolving', 'error'])->default('unresolved');
        });

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
