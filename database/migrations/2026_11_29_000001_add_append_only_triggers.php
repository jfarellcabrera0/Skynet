<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Never-delete enforced in the database for the rest of the memory, not
     * only by Eloquent guards, so a raw query or a bug can't break it:
     *
     * - IMMUTABLE tables: rows can be neither changed nor deleted.
     * - NO_DELETE tables: rows change status (a reminder is sent, a place is
     *   renamed) but are never deleted.
     *
     * The GPS buffer, the notes index, queue, cache and session tables stay
     * deletable on purpose: they are working data, not memory.
     */
    private const IMMUTABLE = ['visits', 'trips', 'action_audit', 'reminder_rules', 'event_classifications'];

    private const NO_DELETE = ['places', 'reminders', 'pending_actions', 'workflows', 'push_log', 'leave_alerts', 'workflow_offers'];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            return;
        }

        foreach ([...self::IMMUTABLE, ...self::NO_DELETE] as $table) {
            DB::unprepared($driver === 'sqlite'
                ? "CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} are never deleted'); END"
                : "CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} are never deleted'");
        }

        foreach (self::IMMUTABLE as $table) {
            DB::unprepared($driver === 'sqlite'
                ? "CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} are append-only'); END"
                : "CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} are append-only'");
        }
    }

    public function down(): void
    {
        foreach ([...self::IMMUTABLE, ...self::NO_DELETE] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
        }

        foreach (self::IMMUTABLE as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_immutable");
        }
    }
};
