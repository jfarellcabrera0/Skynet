<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The GPS buffer: raw fixes from the phone (OwnTracks).
     *
     * Working input, not memory. Visit and trip detection turns closed stays
     * into places, visits and trips (the memory) and then wipes the processed
     * points, as decided: raw routes are never kept.
     */
    public function up(): void
    {
        Schema::create('location_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->decimal('lat', 9, 6);
            $table->decimal('lon', 9, 6);
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->integer('altitude_m')->nullable();
            $table->unsignedSmallInteger('speed_kmh')->nullable();
            $table->unsignedTinyInteger('battery')->nullable();
            // w = Wi-Fi, m = mobile, o = offline
            $table->string('connection', 1)->nullable();
            $table->string('ssid', 64)->nullable();
            $table->string('device', 32)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'recorded_at', 'device']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_points');
    }
};
