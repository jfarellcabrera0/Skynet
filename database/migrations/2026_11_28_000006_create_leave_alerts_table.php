<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One "time to leave" alert per calendar event version, once sent.
     */
    public function up(): void
    {
        Schema::create('leave_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('observation_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamp('leave_at');
            $table->unsignedSmallInteger('minutes');
            $table->string('source', 16);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_alerts');
    }
};
