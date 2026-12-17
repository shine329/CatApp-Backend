<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner quotations, their immutable versions and the append-only review
 * log (M2 spec § 1.2; design § 6.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 40)->unique();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('service_request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->foreignUlid('quotation_request_id')->constrained('quotation_requests')->cascadeOnDelete();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->string('service_category_id', 64);
            $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            $table->string('status', 24)->default('draft');
            $table->jsonb('draft')->nullable();
            $table->unsignedInteger('current_version')->default(0);
            $table->unsignedInteger('approved_version')->nullable();
            $table->text('negotiation_notes')->default('');
            // Root quotation of a group of alternatives (self foreign key added below).
            $table->ulid('alternative_of')->nullable();
            $table->jsonb('revision_request')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('event_id');
            $table->index(['service_request_id', 'status']);
            $table->index(['partner_id', 'status', 'updated_at']);
            $table->index('quotation_request_id');
        });

        // No action on delete: a group of alternatives goes together through the
        // event/invitation cascade. Added after the table exists (self reference).
        Schema::table('quotations', function (Blueprint $table): void {
            $table->foreign('alternative_of')->references('id')->on('quotations');
        });

        Schema::create('quotation_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('kind', 24);
            $table->jsonb('content');
            $table->bigInteger('total');
            $table->bigInteger('items_base');
            $table->bigInteger('discount_total');
            $table->bigInteger('tax_total');
            $table->bigInteger('advance');
            $table->text('reason')->nullable();
            $table->string('author_type', 16);
            $table->foreignUlid('author_id')->constrained('users')->restrictOnDelete();
            $table->string('author_name', 160);
            $table->boolean('partner_agreed')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['quotation_id', 'version']);
        });

        Schema::create('quotation_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->string('action', 32);
            $table->text('note')->nullable();
            $table->unsignedInteger('version')->nullable();
            $table->jsonb('line_comments')->nullable();
            $table->string('by_type', 16);
            $table->string('by_id', 26)->nullable();
            $table->string('by_name', 160);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['quotation_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE quotations ADD CONSTRAINT quotations_status_check CHECK (status IN ('draft','submitted','under_review','revision_requested','approved','rejected','withdrawn','superseded','expired'))");
            DB::statement('ALTER TABLE quotations ADD CONSTRAINT quotations_approved_version_check CHECK (approved_version IS NULL OR approved_version <= current_version)');
            // One main quotation per invitation (mock `existing` lookup); alternatives hang off it.
            DB::statement('CREATE UNIQUE INDEX quotations_one_main_per_invitation ON quotations (quotation_request_id) WHERE alternative_of IS NULL');

            DB::statement("ALTER TABLE quotation_versions ADD CONSTRAINT quotation_versions_kind_check CHECK (kind IN ('partner_submission','partner_revision','negotiated'))");
            DB::statement("ALTER TABLE quotation_versions ADD CONSTRAINT quotation_versions_author_type_check CHECK (author_type IN ('partner','staff'))");

            DB::statement("ALTER TABLE quotation_reviews ADD CONSTRAINT quotation_reviews_action_check CHECK (action IN ('review_started','revision_requested','clarification_requested','approved','rejected','negotiation_note','price_set','override_requested','override_approved','override_rejected','withdrawn','expired','submitted','revised','superseded'))");
            DB::statement("ALTER TABLE quotation_reviews ADD CONSTRAINT quotation_reviews_by_type_check CHECK (by_type IN ('staff','partner','system'))");

            foreach (['quotation_versions', 'quotation_reviews'] as $t) {
                DB::unprepared(<<<SQL
                    CREATE OR REPLACE FUNCTION {$t}_append_only() RETURNS trigger AS \$\$
                    BEGIN
                        RAISE EXCEPTION '{$t} is append-only';
                    END;
                    \$\$ LANGUAGE plpgsql;

                    CREATE TRIGGER {$t}_no_update_delete
                        BEFORE UPDATE OR DELETE ON {$t}
                        FOR EACH ROW EXECUTE FUNCTION {$t}_append_only();
                    SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (['quotation_versions', 'quotation_reviews'] as $t) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_update_delete ON {$t}; DROP FUNCTION IF EXISTS {$t}_append_only();");
            }
        }
        Schema::dropIfExists('quotation_reviews');
        Schema::dropIfExists('quotation_versions');
        Schema::dropIfExists('quotations');
    }
};
