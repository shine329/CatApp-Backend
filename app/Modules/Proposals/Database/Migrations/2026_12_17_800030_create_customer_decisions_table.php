<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer decisions on published proposal versions (append-only; M2 spec
 * § 1.3, design § 6.4/§ 6.5): one accepted decision per proposal version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('proposal_id')->constrained('proposals')->cascadeOnDelete();
            $table->unsignedInteger('proposal_version');
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('package_id', 64)->nullable();
            $table->string('kind', 32);
            $table->jsonb('accepted_line_ids')->default('[]');
            $table->jsonb('selected_optional_ids')->default('[]');
            $table->text('message')->nullable();
            $table->string('channel', 24);
            $table->string('channel_detail', 16)->nullable();
            $table->string('actor_type', 16);
            $table->string('actor_id', 26);
            $table->string('actor_name', 160);
            $table->foreignUlid('recorded_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('total')->nullable();
            $table->string('idempotency_key', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_id', 'created_at']);
            $table->index(['proposal_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE customer_decisions ADD CONSTRAINT customer_decisions_kind_check CHECK (kind IN ('viewed','clarification_requested','modification_requested','accepted','partially_accepted','declined'))");
            DB::statement("ALTER TABLE customer_decisions ADD CONSTRAINT customer_decisions_channel_check CHECK (channel IN ('mobile_app','recorded_by_staff'))");
            DB::statement("ALTER TABLE customer_decisions ADD CONSTRAINT customer_decisions_channel_detail_check CHECK (channel_detail IS NULL OR channel_detail IN ('phone','whatsapp','email','in_person','customer_app'))");
            DB::statement("ALTER TABLE customer_decisions ADD CONSTRAINT customer_decisions_actor_type_check CHECK (actor_type IN ('customer','staff'))");
            DB::statement('ALTER TABLE customer_decisions ADD CONSTRAINT customer_decisions_message_length CHECK (message IS NULL OR char_length(message) <= 2000)');
            DB::statement("CREATE UNIQUE INDEX customer_decisions_one_accept_per_version ON customer_decisions (proposal_id, proposal_version) WHERE kind = 'accepted'");

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION customer_decisions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'customer_decisions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER customer_decisions_no_update_delete
                    BEFORE UPDATE OR DELETE ON customer_decisions
                    FOR EACH ROW EXECUTE FUNCTION customer_decisions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS customer_decisions_no_update_delete ON customer_decisions; DROP FUNCTION IF EXISTS customer_decisions_append_only();');
        }
        Schema::dropIfExists('customer_decisions');
    }
};
