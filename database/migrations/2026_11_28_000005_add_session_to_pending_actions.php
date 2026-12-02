<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The chat session an approval was asked in: a "sí" only approves it in
     * that same session.
     */
    public function up(): void
    {
        Schema::table('pending_actions', function (Blueprint $table) {
            $table->string('session_id', 100)->nullable()->after('token');
        });
    }

    public function down(): void
    {
        Schema::table('pending_actions', function (Blueprint $table) {
            $table->dropColumn('session_id');
        });
    }
};
