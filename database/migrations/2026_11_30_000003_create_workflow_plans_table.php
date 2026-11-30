<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A planned workflow waiting for the user's approval (docs/workflows.md,
     * "Planning"): the graph the brain built, its dry run, and the
     * decision. A repair (phase 5) is a plan for an existing workflow.
     * Never deleted.
     */
    public function up(): void
    {
        Schema::create('workflow_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('session_id', 100)->nullable();
            $table->foreignId('workflow_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('dry_run_id')->nullable()->constrained('workflow_runs')->restrictOnDelete();
            $table->string('objective', 1000);
            $table->string('name', 40);
            $table->string('description', 500);
            $table->json('parameters');
            $table->json('graph');
            // pending | approved | rejected | superseded
            $table->string('status', 12)->default('pending');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'session_id', 'status']);
        });

        $driver = DB::getDriverName();

        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared($driver === 'sqlite'
                ? "CREATE TRIGGER workflow_plans_no_delete BEFORE DELETE ON workflow_plans BEGIN SELECT RAISE(ABORT, 'workflow_plans are never deleted'); END"
                : "CREATE TRIGGER workflow_plans_no_delete BEFORE DELETE ON workflow_plans FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'workflow_plans are never deleted'");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS workflow_plans_no_delete');
        Schema::dropIfExists('workflow_plans');
    }
};
