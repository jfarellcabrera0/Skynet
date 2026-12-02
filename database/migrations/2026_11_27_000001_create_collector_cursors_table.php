<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Bookkeeping for collectors, not memory: one mutable row per collector
     * with the cursor to resume from and the outcome of the last run. A
     * failing collector records last_error here instead of throwing, so one
     * broken source never stops the others.
     */
    public function up(): void
    {
        Schema::create('collector_cursors', function (Blueprint $table) {
            $table->id();
            $table->string('collector', 64)->unique();
            $table->text('cursor')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('collector_cursors');
    }
};
