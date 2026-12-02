<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - workflow_offers: a successful multi-tool turn Skynet offered to save,
     *   with its tool trace. The latest offer in a session is what
     *   guardar_flujo saves.
     * - workflows: saved recipes, replayed as tools (flujo_<name>). Never
     *   deleted; a workflow is turned off or marked broken instead.
     */
    public function up(): void
    {
        Schema::create('workflow_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('session_id', 100)->nullable();
            $table->json('steps');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'session_id']);
        });

        Schema::create('workflows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('workflow_offer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 40)->unique();
            $table->string('description', 500);
            $table->json('parameters');
            $table->json('steps');
            $table->string('signature', 64);
            // active | inactive | broken
            $table->string('status', 16)->default('active');
            $table->unsignedInteger('runs')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflows');
        Schema::dropIfExists('workflow_offers');
    }
};
