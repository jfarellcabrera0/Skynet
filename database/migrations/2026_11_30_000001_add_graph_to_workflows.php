<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Workflows become graphs (docs/workflows.md): steps that reference
     * earlier results and dates, conditions and loops. `steps` keeps the
     * flat list of tool calls for the signature; rows saved before this
     * have no graph and are read as a linear one (Workflow::graph()).
     * `version` counts repairs (phase 5).
     */
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->json('graph')->nullable()->after('steps');
            $table->unsignedInteger('version')->default(1)->after('graph');
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn(['graph', 'version']);
        });
    }
};
