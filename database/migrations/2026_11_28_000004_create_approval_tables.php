<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - pending_actions: external actions waiting for the owner's OK. A row
     *   moves pending → done | failed | rejected | expired and is never deleted.
     * - action_audit: append-only log of every external action that ran or
     *   was refused, however it was decided.
     */
    public function up(): void
    {
        Schema::create('pending_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('tool', 64);
            $table->json('arguments');
            $table->string('summary', 500);
            $table->string('token', 64)->unique();
            $table->string('status', 16)->default('pending');
            $table->string('decided_via', 16)->nullable();
            $table->json('result')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('action_audit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('pending_action_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('tool', 64);
            $table->string('effect', 16);
            $table->json('arguments');
            // preapproved | approved_chat | approved_push | rejected_chat | rejected_push | expired
            $table->string('decision', 32);
            $table->json('result')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_audit');
        Schema::dropIfExists('pending_actions');
    }
};
