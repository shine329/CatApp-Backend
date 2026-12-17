<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quotation requests (= partner invitations) and their append-only
 * follow-up log (M2 spec § 1.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->string('status', 32)->default('sent');
            $table->timestamp('sent_at');
            $table->foreignUlid('sent_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('deadline')->nullable();
            $table->text('decline_reason')->nullable();
            $table->text('clarification_question')->nullable();
            $table->text('clarification_answer')->nullable();
            $table->unsignedInteger('requirement_version_seen')->default(1);
            $table->string('matched_by', 16);
            $table->jsonb('manual_reasons')->default('[]');
            $table->text('withdrawn_reason')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('service_request_id');
            $table->index('event_id');
            $table->index(['partner_id', 'status', 'sent_at']);
            $table->index(['status', 'deadline']);
        });

        Schema::create('quotation_request_follow_ups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_request_id')->constrained('quotation_requests')->cascadeOnDelete();
            $table->foreignUlid('by_id')->constrained('users')->restrictOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['quotation_request_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE quotation_requests ADD CONSTRAINT quotation_requests_status_check CHECK (status IN ('sent','viewed','accepted','declined','clarification_requested','quoted','withdrawn_by_admin','expired'))");
            DB::statement("ALTER TABLE quotation_requests ADD CONSTRAINT quotation_requests_matched_by_check CHECK (matched_by IN ('auto_eligibility','manual'))");
            // Mock "already invited": one open invitation per (service request, partner).
            DB::statement("CREATE UNIQUE INDEX quotation_requests_one_open_per_partner ON quotation_requests (service_request_id, partner_id) WHERE status NOT IN ('withdrawn_by_admin','expired')");

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION quotation_request_follow_ups_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'quotation_request_follow_ups is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER quotation_request_follow_ups_no_update_delete
                    BEFORE UPDATE OR DELETE ON quotation_request_follow_ups
                    FOR EACH ROW EXECUTE FUNCTION quotation_request_follow_ups_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS quotation_request_follow_ups_no_update_delete ON quotation_request_follow_ups; DROP FUNCTION IF EXISTS quotation_request_follow_ups_append_only();');
        }
        Schema::dropIfExists('quotation_request_follow_ups');
        Schema::dropIfExists('quotation_requests');
    }
};
