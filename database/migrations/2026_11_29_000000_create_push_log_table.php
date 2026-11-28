<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every push decision: sent, deferred to the end of quiet hours, or
     * dropped by the daily cap; plus the owner's "No me sirve" feedback,
     * which lowers the priority of that kind of notification.
     */
    public function up(): void
    {
        Schema::create('push_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('notification_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 32);
            $table->string('title');
            // sent | deferred | dropped_cap | failed
            $table->string('status', 16);
            $table->unsignedTinyInteger('priority');
            $table->string('token', 48)->nullable()->unique();
            $table->string('feedback', 16)->nullable();
            $table->timestamp('feedback_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['type', 'feedback']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_log');
    }
};
