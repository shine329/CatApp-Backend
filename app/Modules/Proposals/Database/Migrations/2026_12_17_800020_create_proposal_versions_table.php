<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Published proposal versions (append-only; M2 spec § 1.3, design § 6.4).
 * `customer_snapshot` is the allow-listed customer view written once at
 * publish (spec § 6); the app reads only that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('proposal_id')->constrained('proposals')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('content');
            $table->jsonb('customer_snapshot');
            $table->jsonb('service_request_ids')->default('[]');
            $table->date('valid_until');
            $table->timestamp('published_at');
            $table->foreignUlid('published_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['proposal_id', 'version']);
            $table->index('valid_until');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION proposal_versions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'proposal_versions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER proposal_versions_no_update_delete
                    BEFORE UPDATE OR DELETE ON proposal_versions
                    FOR EACH ROW EXECUTE FUNCTION proposal_versions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS proposal_versions_no_update_delete ON proposal_versions; DROP FUNCTION IF EXISTS proposal_versions_append_only();');
        }
        Schema::dropIfExists('proposal_versions');
    }
};
