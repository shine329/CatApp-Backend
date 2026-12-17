<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The picked point behind `events.location` (location-based matching). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->double('location_lat')->nullable();
            $table->double('location_lng')->nullable();
            $table->string('location_place_id', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn(['location_lat', 'location_lng', 'location_place_id']);
        });
    }
};
