<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The activity feed (M1 spec § 6.1), shared by events, customers and
 * partners: console `ActivityEntry` (`entityType`/`entityId` = subject).
 * Entries are internal (staff-only) unless written as customer-visible.
 * Append-only: a trigger refuses updates and deletes on PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->nullable()->constrained('events')->restrictOnDelete();
            $table->string('subject_type', 32);
            $table->string('subject_id', 26);
            $table->string('title', 255);
            $table->text('detail')->nullable();
            $table->string('actor_kind', 16);
            $table->string('actor_id', 26)->nullable();
            $table->string('actor_name', 160);
            $table->boolean('internal')->default(true);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_id', 'created_at']);
            $table->index(['subject_type', 'subject_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE activity_entries ADD CONSTRAINT activity_entries_actor_kind_check CHECK (actor_kind IN ('staff','partner','customer','system'))");
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION activity_entries_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'activity_entries is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER activity_entries_no_update_delete
                    BEFORE UPDATE OR DELETE ON activity_entries
                    FOR EACH ROW EXECUTE FUNCTION activity_entries_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS activity_entries_no_update_delete ON activity_entries; DROP FUNCTION IF EXISTS activity_entries_append_only();');
        }
        Schema::dropIfExists('activity_entries');
    }
};
