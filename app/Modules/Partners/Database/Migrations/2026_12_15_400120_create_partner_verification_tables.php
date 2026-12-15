<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verification documents and the verification history (spec § 5.1). The
 * history is append-only: the model refuses updates and deletes, and on
 * PostgreSQL a trigger refuses them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_documents', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('label', 255);
            // One attachment belongs to at most one partner document.
            $table->foreignUlid('attachment_id')->unique()->constrained('attachments')->restrictOnDelete();
            $table->string('status', 16)->default('submitted');
            $table->string('note', 1000)->nullable();
            $table->timestamps();
            $table->index(['partner_id', 'created_at']);
        });

        Schema::create('partner_verifications', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->string('action', 24);
            $table->string('note', 1000)->nullable();
            $table->ulid('by_id')->nullable();
            $table->string('by_name', 160);
            $table->timestamp('at')->useCurrent();
            $table->index(['partner_id', 'at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE partner_documents ADD CONSTRAINT partner_documents_type_check CHECK (type IN ('gst','pan','fssai','trade_license','bank','id_proof','other'))");
            DB::statement("ALTER TABLE partner_documents ADD CONSTRAINT partner_documents_status_check CHECK (status IN ('submitted','accepted','rejected'))");
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION partner_verifications_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'partner_verifications is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER partner_verifications_no_update_delete
                    BEFORE UPDATE OR DELETE ON partner_verifications
                    FOR EACH ROW EXECUTE FUNCTION partner_verifications_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS partner_verifications_no_update_delete ON partner_verifications; DROP FUNCTION IF EXISTS partner_verifications_append_only();');
        }
        Schema::dropIfExists('partner_verifications');
        Schema::dropIfExists('partner_documents');
    }
};
