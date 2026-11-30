<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Earlier versions of a workflow, kept when a repair replaces its graph
     * (docs/workflows.md, "Repair"). Immutable: never changed or deleted.
     */
    public function up(): void
    {
        Schema::create('workflow_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('graph');
            $table->json('parameters');
            $table->foreignId('replaced_by_plan_id')->nullable()->constrained('workflow_plans')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workflow_id', 'version']);
        });

        $driver = DB::getDriverName();

        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            foreach (['DELETE' => 'never deleted', 'UPDATE' => 'append-only'] as $event => $why) {
                $name = 'workflow_versions_'.strtolower($event === 'DELETE' ? 'no_delete' : 'immutable');
                DB::unprepared($driver === 'sqlite'
                    ? "CREATE TRIGGER {$name} BEFORE {$event} ON workflow_versions BEGIN SELECT RAISE(ABORT, 'workflow_versions are {$why}'); END"
                    : "CREATE TRIGGER {$name} BEFORE {$event} ON workflow_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'workflow_versions are {$why}'");
            }
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS workflow_versions_no_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS workflow_versions_immutable');
        Schema::dropIfExists('workflow_versions');
    }
};
