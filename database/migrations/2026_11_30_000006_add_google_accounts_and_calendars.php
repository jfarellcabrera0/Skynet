<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Several Google accounts per owner (added from the Android app):
     *
     * - google_tokens loses UNIQUE(user_id) and gains the account's email and
     *   an is_primary flag. The primary account keeps everything it did
     *   (Gmail, crear_evento); extra accounts only bring calendars.
     * - google_calendars: each account's calendars and whether Skynet reads
     *   them (agenda, reminders, leave alerts).
     *
     * The existing row becomes the primary account; its email is filled in on
     * the next reconnect.
     */
    public function up(): void
    {
        Schema::table('google_tokens', function (Blueprint $table) {
            // MySQL needs an index for the foreign key before the unique one goes.
            $table->index('user_id', 'google_tokens_user_id_index');
        });

        Schema::table('google_tokens', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
            $table->string('email')->nullable()->after('user_id');
            $table->boolean('is_primary')->default(false)->after('email');
        });

        DB::table('google_tokens')->update(['is_primary' => true]);

        Schema::create('google_calendars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('google_token_id')->constrained()->cascadeOnDelete();
            $table->string('calendar_id');
            $table->string('summary');
            $table->string('color', 16)->nullable();
            // The account's own main calendar (Google's "primary").
            $table->boolean('is_primary')->default(false);
            $table->boolean('selected')->default(false);
            $table->timestamps();

            $table->unique(['google_token_id', 'calendar_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_calendars');

        Schema::table('google_tokens', function (Blueprint $table) {
            $table->dropColumn(['email', 'is_primary']);
            $table->unique('user_id');
        });

        Schema::table('google_tokens', function (Blueprint $table) {
            $table->dropIndex('google_tokens_user_id_index');
        });
    }
};
