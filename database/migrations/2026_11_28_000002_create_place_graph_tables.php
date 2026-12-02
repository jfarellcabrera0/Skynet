<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Location memory as a graph: places are nodes, trips are edges between
     * visits. No route shapes are kept, only where, when and how long.
     *
     * visits and trips are append-only. places hold running totals and a
     * name, which the owner can set; their history lives in the visits.
     */
    public function up(): void
    {
        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('lat', 9, 6);
            $table->decimal('lon', 9, 6);
            $table->unsignedSmallInteger('radius_m');
            $table->string('name')->nullable();
            // owner | geocoder
            $table->string('name_source', 16)->nullable();
            $table->string('category', 64)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('ssid', 64)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->unsignedInteger('visit_count')->default(0);
            $table->unsignedBigInteger('total_seconds')->default(0);
            $table->timestamps();
        });

        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->timestamp('arrived_at');
            $table->timestamp('departed_at');
            $table->unsignedInteger('duration_seconds');
            $table->unsignedSmallInteger('point_count');
            $table->string('ssid', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'arrived_at']);
            $table->index(['user_id', 'departed_at']);
        });

        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_visit_id')->constrained('visits')->restrictOnDelete();
            $table->foreignId('to_visit_id')->unique()->constrained('visits')->restrictOnDelete();
            $table->foreignId('from_place_id')->constrained('places')->restrictOnDelete();
            $table->foreignId('to_place_id')->constrained('places')->restrictOnDelete();
            $table->timestamp('departed_at');
            $table->timestamp('arrived_at');
            $table->unsignedInteger('duration_seconds');
            $table->unsignedInteger('distance_m');
            $table->string('mode', 16)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['from_place_id', 'to_place_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trips');
        Schema::dropIfExists('visits');
        Schema::dropIfExists('places');
    }
};
