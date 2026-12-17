<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The partner's business base point (location-based matching). Service area
 * items in `service_areas` jsonb gain optional `placeId`, `lat`, `lng`; no
 * column change is needed for those.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_partners', function (Blueprint $table): void {
            $table->double('location_lat')->nullable();
            $table->double('location_lng')->nullable();
            $table->string('location_place_id', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_partners', function (Blueprint $table): void {
            $table->dropColumn(['location_lat', 'location_lng', 'location_place_id']);
        });
    }
};
