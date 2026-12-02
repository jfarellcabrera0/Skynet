<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The life-log memory: one row per observed fact (a calendar event version,
     * a chat message, a location point...). Append-only by design:
     *  - a change to the same subject is a NEW row whose supersedes_id points
     *    at the previous version;
     *  - a wrong fact is soft-retracted (retracted_at + reason), once;
     *  - nothing is ever deleted or rewritten.
     *
     * Triggers enforce this below the application, so a stray query builder
     * delete() or update() fails too. The user FK restricts deletes instead
     * of cascading, for the same reason.
     *
     * dedupe_key hashes the content together with the version it supersedes,
     * so UNIQUE(user_id, source, dedupe_key) makes concurrent collector runs
     * idempotent while still allowing a subject to return to an earlier state
     * (A → B → A yields three rows).
     */
    public function up(): void
    {
        Schema::create('observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // Collector that produced it, e.g. calendar, conversations, owntracks.
            $table->string('source', 64);
            // What it is within the source, e.g. event, user_message, point.
            $table->string('kind', 64);
            // Stable identity of the observed thing across versions.
            $table->string('subject_key', 191);
            // When the observed thing happens or happened (event start, message time).
            $table->timestamp('occurred_at');
            $table->json('payload');
            $table->char('dedupe_key', 64);
            $table->foreignId('supersedes_id')->nullable()->constrained('observations')->restrictOnDelete();
            $table->timestamp('retracted_at')->nullable();
            $table->string('retraction_reason')->nullable();
            // Ingestion time. There is no updated_at: rows are immutable.
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'source', 'dedupe_key']);
            $table->index(['user_id', 'source', 'subject_key']);
            $table->index(['user_id', 'occurred_at']);
        });

        match (DB::getDriverName()) {
            'sqlite' => $this->createSqliteTriggers(),
            'mysql', 'mariadb' => $this->createMysqlTriggers(),
            default => null,
        };
    }

    /**
     * Reverse the migrations.
     *
     * Dropping the table destroys the life log, so destructive migrate
     * commands are prohibited by default (config/observations.php).
     */
    public function down(): void
    {
        Schema::dropIfExists('observations');
    }

    private function createSqliteTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER observations_no_delete BEFORE DELETE ON observations
            BEGIN
                SELECT RAISE(ABORT, 'observations are append-only: delete is not allowed');
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER observations_immutable
            BEFORE UPDATE OF id, user_id, source, kind, subject_key, occurred_at, payload, dedupe_key, supersedes_id, created_at
            ON observations
            BEGIN
                SELECT RAISE(ABORT, 'observations are append-only: only retraction may change a row');
            END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER observations_retract_once
            BEFORE UPDATE OF retracted_at, retraction_reason ON observations
            WHEN OLD.retracted_at IS NOT NULL
            BEGIN
                SELECT RAISE(ABORT, 'observations are append-only: a retraction is final');
            END
            SQL);
    }

    /**
     * MySQL with binary logging needs log_bin_trust_function_creators=1 for a
     * non-SUPER user to create triggers (set in docker-compose.yml).
     */
    private function createMysqlTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER observations_no_delete BEFORE DELETE ON observations
            FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'observations are append-only: delete is not allowed'
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER observations_immutable BEFORE UPDATE ON observations
            FOR EACH ROW
            BEGIN
                IF OLD.retracted_at IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'observations are append-only: a retraction is final';
                END IF;
                IF NOT (NEW.id <=> OLD.id
                    AND NEW.user_id <=> OLD.user_id
                    AND NEW.source <=> OLD.source
                    AND NEW.kind <=> OLD.kind
                    AND NEW.subject_key <=> OLD.subject_key
                    AND NEW.occurred_at <=> OLD.occurred_at
                    AND NEW.payload <=> OLD.payload
                    AND NEW.dedupe_key <=> OLD.dedupe_key
                    AND NEW.supersedes_id <=> OLD.supersedes_id
                    AND NEW.created_at <=> OLD.created_at) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'observations are append-only: only retraction may change a row';
                END IF;
            END
            SQL);
    }
};
