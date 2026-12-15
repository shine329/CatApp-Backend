<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Service requests (one per requested service of an event), their
 * append-only requirement revisions and attachment links (M1 spec § 6.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 40)->nullable()->unique();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('service_category_id', 64);
            $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            $table->string('form_schema_key', 64);
            $table->unsignedInteger('schema_version')->default(1);
            $table->jsonb('answers')->default('{}');
            $table->text('notes')->default('');
            $table->boolean('clarification_open')->default(false);
            $table->timestamp('quotation_deadline')->nullable();
            $table->ulid('preferred_partner_id')->nullable();
            $table->boolean('alternative_partner_requested')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->string('status_internal', 32)->default('pendingReview');
            $table->string('status_customer', 32)->default('pending_review');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['event_id', 'sort_order']);
            $table->index(['service_category_id', 'status_internal']);
        });

        Schema::create('requirement_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('answers')->default('{}');
            $table->text('notes')->default('');
            $table->unsignedInteger('schema_version')->default(1);
            $table->string('changed_by_type', 16); // staff | customer | system
            $table->string('changed_by_id', 26)->nullable();
            $table->string('changed_by_name', 160);
            $table->text('reason')->nullable();
            $table->boolean('material')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['service_request_id', 'version']);
        });

        Schema::create('service_request_attachments', function (Blueprint $table): void {
            $table->foreignUlid('service_request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->foreignUlid('attachment_id')->constrained('attachments')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['service_request_id', 'attachment_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // One live request per service on an event; cancelled ones may be re-added.
            DB::statement('CREATE UNIQUE INDEX service_requests_one_live_per_service ON service_requests (event_id, service_category_id) WHERE cancelled_at IS NULL');

            // Revisions are append-only. Deleting a whole service request (app drafts
            // only) is allowed through the cascade; direct edits are not.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION requirement_revisions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'requirement_revisions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER requirement_revisions_no_update
                    BEFORE UPDATE ON requirement_revisions
                    FOR EACH ROW EXECUTE FUNCTION requirement_revisions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS requirement_revisions_no_update ON requirement_revisions; DROP FUNCTION IF EXISTS requirement_revisions_append_only();');
        }
        Schema::dropIfExists('service_request_attachments');
        Schema::dropIfExists('requirement_revisions');
        Schema::dropIfExists('service_requests');
    }
};
