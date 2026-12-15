<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Events (M1 spec § 6.1; design § 6.3): the union of the console `CatEvent`
 * and the mobile `Event`. `status_internal` / `status_customer` are derived
 * (spec § 6.2, § 6.3) and stored by every Action that touches the event, so
 * lists filter and sort on them in SQL.
 *
 * Money is integer paise. Customer-created drafts have no reference until
 * they are submitted (spec § 1.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 32)->nullable()->unique();
            $table->foreignUlid('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('name', 160)->default('');
            $table->string('category_id', 64)->nullable();
            $table->foreign('category_id')->references('id')->on('event_categories')->restrictOnDelete();
            $table->string('custom_category_name', 120)->nullable();

            $table->date('date')->nullable();
            $table->boolean('date_flexible')->default(false);
            $table->boolean('date_undecided')->default(false);
            $table->jsonb('alternative_dates')->default('[]');
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->unsignedInteger('guest_count')->nullable();

            $table->string('location', 200)->default('');
            $table->boolean('location_undecided')->default(false);
            $table->string('venue_kind', 24)->default('undecided');
            $table->string('venue_name', 160)->nullable();
            $table->text('venue_address')->default('');
            $table->string('setting', 16)->default('undecided');
            $table->text('description')->default('');

            $table->string('budget_mode', 16)->default('undecided');
            $table->bigInteger('budget_amount')->nullable();
            $table->bigInteger('budget_min')->nullable();
            $table->bigInteger('budget_max')->nullable();
            $table->boolean('budget_flexible')->default(true);

            $table->jsonb('preferences')->default('[]');
            $table->jsonb('category_answers')->default('{}');
            $table->unsignedInteger('category_schema_version')->nullable();
            $table->text('other_services_note')->default('');
            $table->boolean('needs_service_help')->default(false);
            $table->unsignedSmallInteger('wizard_step')->default(0);

            $table->string('lead_source', 24);
            $table->foreignUlid('created_by_staff_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUlid('assigned_executive_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('priority', 8)->default('normal');
            $table->timestamp('requirements_verified_at')->nullable();
            $table->boolean('clarification_open')->default(false);
            $table->boolean('is_draft')->default(true);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('cancelled_by', 8)->nullable();
            $table->text('customer_visible_notes')->nullable();

            $table->string('status_internal', 32)->default('draft');
            $table->string('status_customer', 32)->default('draft');
            $table->timestamp('last_activity_at')->useCurrent();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('status_internal');
            $table->index(['assigned_executive_id', 'status_internal']);
            $table->index('customer_id');
            $table->index('date');
            $table->index('last_activity_at');
        });

        // Links of uploaded files to an event. Attachments keep their own visibility (M0).
        Schema::create('event_attachments', function (Blueprint $table): void {
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('attachment_id')->constrained('attachments')->restrictOnDelete();
            $table->string('added_by_type', 16); // staff | customer
            $table->string('added_by_id', 26)->nullable();
            // Mobile wizard metadata: the service an inspiration/reference file belongs to.
            $table->string('service_category_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['event_id', 'attachment_id']);
            $table->index('attachment_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_setting_check CHECK (setting IN ('indoor','outdoor','both','undecided'))");
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_venue_kind_check CHECK (venue_kind IN ('home','booked','need_suggestions','other','undecided'))");
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_budget_mode_check CHECK (budget_mode IN ('amount','range','undecided'))");
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_priority_check CHECK (priority IN ('low','normal','high','urgent'))");
            DB::statement("ALTER TABLE events ADD CONSTRAINT events_cancelled_by_check CHECK (cancelled_by IS NULL OR cancelled_by IN ('customer','staff'))");
            DB::statement('ALTER TABLE events ADD CONSTRAINT events_guest_count_check CHECK (guest_count IS NULL OR guest_count <= 1000000)');
            DB::statement('ALTER TABLE events ADD CONSTRAINT events_reference_when_submitted CHECK (is_draft OR reference IS NOT NULL)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('event_attachments');
        Schema::dropIfExists('events');
    }
};
