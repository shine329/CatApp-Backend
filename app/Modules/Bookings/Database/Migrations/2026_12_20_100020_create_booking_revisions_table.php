<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking history (M3 spec § 2.2): append-only (trigger rejects UPDATE and
 * DELETE on PostgreSQL, like the M2 history tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('summary', 255);
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->string('by_kind', 16);
            $table->string('by_id', 64)->nullable();
            $table->string('by_name', 160);
            $table->text('reason')->nullable();
            $table->timestamp('created_at');

            $table->index(['booking_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE booking_revisions ADD CONSTRAINT booking_revisions_kind_check CHECK (kind IN ('created','status','reschedule','partner_replaced','scope_change','note'))");
            DB::statement("ALTER TABLE booking_revisions ADD CONSTRAINT booking_revisions_by_kind_check CHECK (by_kind IN ('staff','partner','customer','system'))");
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION booking_revisions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'booking_revisions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER booking_revisions_no_update_delete
                    BEFORE UPDATE OR DELETE ON booking_revisions
                    FOR EACH ROW EXECUTE FUNCTION booking_revisions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS booking_revisions_no_update_delete ON booking_revisions; DROP FUNCTION IF EXISTS booking_revisions_append_only();');
        }
        Schema::dropIfExists('booking_revisions');
    }
};
