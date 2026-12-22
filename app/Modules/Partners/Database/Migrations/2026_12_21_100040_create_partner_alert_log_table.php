<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3b § B1: one row per partner alert per channel (`App\Shared\Alerts`),
 * unique on (partner, channel, dedupe key) so a retry or an idempotent
 * replay never sends twice. Never stores recipient addresses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_alert_log', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('type', 48);
            $table->string('dedupe_key', 191);
            $table->string('status', 16);
            $table->unsignedSmallInteger('recipients')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['partner_id', 'channel', 'dedupe_key']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE partner_alert_log ADD CONSTRAINT partner_alert_log_status_check CHECK (status IN ('pending','sent','failed','skipped'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_alert_log');
    }
};
