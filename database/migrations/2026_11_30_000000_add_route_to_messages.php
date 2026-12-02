<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The routing-tree leaves chosen for an assistant turn, so the next
     * message can be routed as a follow-up ("a las 9" after "¿a qué hora?").
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->json('route')->nullable()->after('tool_trace');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('route');
        });
    }
};
