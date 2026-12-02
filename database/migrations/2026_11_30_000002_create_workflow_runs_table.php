<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - workflow_runs: every live or dry run of a workflow graph, with its
     *   step log, so a failed run can be resumed (completed effect steps
     *   are reused, never repeated) and repaired. Never deleted.
     * - workflows.consecutive_failures: runs that failed in a row; past
     *   workflows.failures_before_repair the workflow needs repair.
     */
    public function up(): void
    {
        Schema::create('workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('workflow_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('resumed_from_id')->nullable()->constrained('workflow_runs')->restrictOnDelete();
            $table->string('mode', 8); // live | dry
            $table->string('status', 12); // running | done | stopped | failed
            $table->json('graph');
            $table->json('parameters');
            $table->json('steps')->nullable();
            $table->json('failure')->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['workflow_id', 'id']);
        });

        Schema::table('workflows', function (Blueprint $table) {
            $table->unsignedInteger('consecutive_failures')->default(0)->after('runs');
        });

        $driver = DB::getDriverName();

        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared($driver === 'sqlite'
                ? "CREATE TRIGGER workflow_runs_no_delete BEFORE DELETE ON workflow_runs BEGIN SELECT RAISE(ABORT, 'workflow_runs are never deleted'); END"
                : "CREATE TRIGGER workflow_runs_no_delete BEFORE DELETE ON workflow_runs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'workflow_runs are never deleted'");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS workflow_runs_no_delete');

        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn('consecutive_failures');
        });

        Schema::dropIfExists('workflow_runs');
    }
};
