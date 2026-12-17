<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accepted proposal lines: the M2→M3 bridge (M2 spec § 1.3). One row per
 * accepted line with every figure the mock puts on a booking; M3 turns each
 * into a booking (`booking_id`). Only `booking_id` and `released_*` change
 * after insert (model guard). One live acceptance per service request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accepted_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('decision_id')->constrained('customer_decisions')->restrictOnDelete();
            $table->foreignUlid('proposal_id')->constrained('proposals')->restrictOnDelete();
            $table->unsignedInteger('proposal_version');
            $table->string('package_id', 64);
            $table->string('line_id', 64);
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('service_request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->string('service_category_id', 64);
            $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->foreignUlid('quotation_id')->constrained('quotations')->restrictOnDelete();
            $table->unsignedInteger('quotation_version');
            $table->string('title', 255);
            $table->bigInteger('line_payable');
            $table->jsonb('optional_ids')->default('[]');
            $table->bigInteger('extras_amount')->default(0);
            $table->bigInteger('agreed_amount');
            $table->bigInteger('partner_payable');
            $table->bigInteger('commission');
            $table->bigInteger('advance_amount');
            $table->ulid('booking_id')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->text('released_reason')->nullable();
            $table->timestamps();

            $table->index('event_id');
            $table->index('proposal_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE accepted_lines ADD CONSTRAINT accepted_lines_amounts_check CHECK (line_payable >= 0 AND extras_amount >= 0 AND agreed_amount >= 0 AND partner_payable >= 0 AND advance_amount >= 0)');
            // Mock "this service already has a booking": one live acceptance per service.
            DB::statement('CREATE UNIQUE INDEX accepted_lines_one_live_per_service ON accepted_lines (service_request_id) WHERE released_at IS NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accepted_lines');
    }
};
