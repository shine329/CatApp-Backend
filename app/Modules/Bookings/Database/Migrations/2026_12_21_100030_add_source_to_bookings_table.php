<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3b § A3: a booking records where it came from (`proposal` | `quotation`).
 * A booking from a directly accepted quotation has no proposal, proposal line
 * or decision. Safe on PostgreSQL with data (constant default, metadata-only
 * `DROP NOT NULL`, checks added `NOT VALID` then validated).
 */
return new class extends Migration
{
    private const PROPOSAL_COLUMNS = ['proposal_id', 'proposal_version', 'proposal_line_id', 'decision_id'];

    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->string('source', 16)->default('proposal');
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (self::PROPOSAL_COLUMNS as $column) {
                DB::statement("ALTER TABLE bookings ALTER COLUMN {$column} DROP NOT NULL");
            }
            DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_source_check CHECK (source IN ('proposal','quotation')) NOT VALID");
            DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_origin_check CHECK (
                (source = 'proposal' AND proposal_id IS NOT NULL AND proposal_version IS NOT NULL AND proposal_line_id IS NOT NULL AND decision_id IS NOT NULL)
                OR (source = 'quotation' AND proposal_id IS NULL AND decision_id IS NULL)
            ) NOT VALID");
            DB::statement('ALTER TABLE bookings VALIDATE CONSTRAINT bookings_source_check');
            DB::statement('ALTER TABLE bookings VALIDATE CONSTRAINT bookings_origin_check');
        } else {
            Schema::table('bookings', function (Blueprint $table): void {
                $table->ulid('proposal_id')->nullable()->change();
                $table->unsignedInteger('proposal_version')->nullable()->change();
                $table->string('proposal_line_id', 64)->nullable()->change();
                $table->ulid('decision_id')->nullable()->change();
            });
        }
    }

    /** Fails while quotation-source bookings exist. */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_origin_check');
            DB::statement('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_source_check');
            foreach (self::PROPOSAL_COLUMNS as $column) {
                DB::statement("ALTER TABLE bookings ALTER COLUMN {$column} SET NOT NULL");
            }
        }
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
