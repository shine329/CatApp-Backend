<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3b § A3: an accepted line can come from a quotation the customer accepted
 * directly in the app (`source = 'quotation'`). Such a line has no proposal,
 * decision, package or proposal line; it pins the pricing decision instead.
 *
 * Safe on PostgreSQL with data: the new column has a constant default (no
 * rewrite), `DROP NOT NULL` is metadata-only, and the check constraints are
 * added `NOT VALID` then validated (no long exclusive lock). Existing rows are
 * all `proposal` rows with every proposal column set, so they validate.
 */
return new class extends Migration
{
    private const PROPOSAL_COLUMNS = ['decision_id', 'proposal_id', 'proposal_version', 'package_id', 'line_id'];

    public function up(): void
    {
        Schema::table('accepted_lines', function (Blueprint $table): void {
            $table->string('source', 16)->default('proposal');
            $table->foreignUlid('pricing_decision_id')->nullable()->constrained('pricing_decisions')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (self::PROPOSAL_COLUMNS as $column) {
                DB::statement("ALTER TABLE accepted_lines ALTER COLUMN {$column} DROP NOT NULL");
            }
            DB::statement("ALTER TABLE accepted_lines ADD CONSTRAINT accepted_lines_source_check CHECK (source IN ('proposal','quotation')) NOT VALID");
            DB::statement("ALTER TABLE accepted_lines ADD CONSTRAINT accepted_lines_origin_check CHECK (
                (source = 'proposal' AND decision_id IS NOT NULL AND proposal_id IS NOT NULL AND proposal_version IS NOT NULL AND package_id IS NOT NULL AND line_id IS NOT NULL)
                OR (source = 'quotation' AND pricing_decision_id IS NOT NULL AND decision_id IS NULL AND proposal_id IS NULL)
            ) NOT VALID");
            DB::statement('ALTER TABLE accepted_lines VALIDATE CONSTRAINT accepted_lines_source_check');
            DB::statement('ALTER TABLE accepted_lines VALIDATE CONSTRAINT accepted_lines_origin_check');
            DB::statement('CREATE INDEX accepted_lines_quotation_id_index ON accepted_lines (quotation_id)');
        } else {
            Schema::table('accepted_lines', function (Blueprint $table): void {
                $table->ulid('decision_id')->nullable()->change();
                $table->ulid('proposal_id')->nullable()->change();
                $table->unsignedInteger('proposal_version')->nullable()->change();
                $table->string('package_id', 64)->nullable()->change();
                $table->string('line_id', 64)->nullable()->change();
                $table->index('quotation_id');
            });
        }
    }

    /** Fails while quotation-source rows exist (their proposal columns are null). */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS accepted_lines_quotation_id_index');
            DB::statement('ALTER TABLE accepted_lines DROP CONSTRAINT IF EXISTS accepted_lines_origin_check');
            DB::statement('ALTER TABLE accepted_lines DROP CONSTRAINT IF EXISTS accepted_lines_source_check');
            foreach (self::PROPOSAL_COLUMNS as $column) {
                DB::statement("ALTER TABLE accepted_lines ALTER COLUMN {$column} SET NOT NULL");
            }
        } else {
            Schema::table('accepted_lines', function (Blueprint $table): void {
                $table->dropIndex(['quotation_id']);
            });
        }
        Schema::table('accepted_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pricing_decision_id');
            $table->dropColumn('source');
        });
    }
};
