<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bookings (M3 spec § 2.1): one per accepted proposal line, pinned to its
 * origin (proposal / quotation versions, decision). Money is integer paise;
 * `margin` = agreed − partner payable (DB check). One live booking per
 * service request (partial unique, status ≠ cancelled).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 32)->unique();
            $table->foreignUlid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUlid('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignUlid('service_request_id')->constrained('service_requests')->restrictOnDelete();
            $table->string('service_category_id', 64);
            $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->foreignUlid('accepted_line_id')->unique()->constrained('accepted_lines')->restrictOnDelete();
            $table->foreignUlid('proposal_id')->constrained('proposals')->restrictOnDelete();
            $table->unsignedInteger('proposal_version');
            $table->string('proposal_line_id', 64);
            $table->foreignUlid('quotation_id')->constrained('quotations')->restrictOnDelete();
            $table->unsignedInteger('quotation_version');
            $table->foreignUlid('decision_id')->constrained('customer_decisions')->restrictOnDelete();
            $table->string('package_name', 255);
            $table->jsonb('scope')->default('[]');
            $table->jsonb('selected_optional_ids')->default('[]');
            $table->date('service_date')->nullable();
            $table->string('start_time', 5)->nullable();
            $table->string('location', 500)->default('');
            $table->bigInteger('agreed_amount');
            $table->bigInteger('partner_payable');
            $table->bigInteger('margin');
            $table->string('status', 32)->default('confirmation_pending');
            $table->string('status_before_cancellation', 32)->nullable();
            $table->boolean('partner_reconfirmed')->default(false);
            $table->timestamp('partner_confirmed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignUlid('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('completed_by_partner_at')->nullable();
            $table->text('completion_note')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('dispute_reason')->nullable();
            $table->foreignUlid('assigned_executive_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('event_id');
            $table->index('customer_id');
            $table->index(['partner_id', 'service_date']);
            $table->index('status');
        });

        if (DB::getDriverName() === 'pgsql') {
            $statuses = "'confirmation_pending','partner_confirmation_pending','confirmed','preparation','in_progress','completed','reschedule_requested','cancellation_requested','cancelled','disputed'";
            DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_status_check CHECK (status IN ({$statuses}))");
            DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_status_before_cancellation_check CHECK (status_before_cancellation IS NULL OR status_before_cancellation IN ({$statuses}))");
            DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_amounts_check CHECK (agreed_amount >= 0 AND partner_payable >= 0 AND margin = agreed_amount - partner_payable)');
            // Mock "this service already has booking {ref}": one live booking per service.
            DB::statement("CREATE UNIQUE INDEX bookings_one_live_per_service ON bookings (service_request_id) WHERE status <> 'cancelled'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
