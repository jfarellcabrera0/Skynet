<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Importance-based calendar reminders.
     *
     * - event_classifications: one row per calendar event *version* (an
     *   observation), written once. A moved event is a new observation and so
     *   gets its own classification.
     * - reminders: the schedule. Rows are never deleted; a reminder that no
     *   longer applies (event moved, rule changed, event cancelled) changes
     *   status instead, and the replacement is a new row.
     * - reminder_rules: corrections the owner dictates ("avísame de las bodas
     *   un mes antes"). Append-only; the newest matching rule wins.
     */
    public function up(): void
    {
        Schema::create('event_classifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('observation_id')->unique()->constrained()->restrictOnDelete();
            $table->string('subject_key', 191);
            $table->string('category', 32);
            $table->unsignedTinyInteger('importance');
            $table->string('classified_by', 16);
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'subject_key']);
        });

        Schema::create('reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('observation_id')->constrained()->restrictOnDelete();
            $table->string('subject_key', 191);
            $table->smallInteger('days_before');
            $table->timestamp('remind_at');
            $table->timestamp('event_start');
            $table->string('title');
            $table->string('body', 500);
            // pending → sent | superseded | cancelled
            $table->string('status', 16)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['observation_id', 'days_before']);
            $table->index(['status', 'remind_at']);
            $table->index(['user_id', 'subject_key']);
        });

        Schema::create('reminder_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // A category name or a word that appears in event titles.
            $table->string('pattern', 100);
            $table->json('days_before');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_rules');
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('event_classifications');
    }
};
