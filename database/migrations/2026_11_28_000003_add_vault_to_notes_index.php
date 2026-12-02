<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * notes_index now covers several vaults, so a chunk is identified by its
     * vault too. Existing rows came from the personal vault ("main").
     */
    public function up(): void
    {
        Schema::table('notes_index', function (Blueprint $table) {
            $table->string('vault', 32)->default('main')->after('user_id');
        });

        Schema::table('notes_index', function (Blueprint $table) {
            $table->dropUnique(['path', 'chunk_index']);
            $table->unique(['user_id', 'vault', 'path', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::table('notes_index', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'vault', 'path', 'chunk_index']);
            $table->unique(['path', 'chunk_index']);
            $table->dropColumn('vault');
        });
    }
};
