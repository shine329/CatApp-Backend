<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Push targets and sign-in devices (design § 6.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulidMorphs('owner');
            $table->string('installation_id', 128);
            $table->string('platform', 16);
            $table->text('fcm_token')->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('device_name', 120)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'installation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
