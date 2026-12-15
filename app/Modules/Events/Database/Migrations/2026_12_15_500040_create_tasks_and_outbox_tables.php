<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decision 3: `tasks` and `outbox_events` exist from M1 (no endpoints, no
 * consumer yet) so automatic workflow tasks and notification intents are
 * recorded for real and M4 inherits the data.
 *
 *   tasks         — spec § 9.2; at most one open/in-progress task per `auto_key`.
 *   outbox_events — spec § 9.3; one row per notification intent and
 *                   recipient, deduplicated per recipient.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->foreignUlid('event_id')->nullable()->constrained('events')->cascadeOnDelete();
            $table->string('related_type', 32)->nullable();
            $table->string('related_id', 26)->nullable();
            $table->string('related_label', 64)->nullable();
            $table->foreignUlid('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('open');
            $table->string('priority', 8)->default('normal');
            $table->timestamp('due_at');
            $table->string('auto_key', 120)->nullable();
            // null = created by the CatApp workflow ("system").
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->text('completion_note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['event_id', 'status', 'due_at']);
            $table->index(['assignee_id', 'status', 'due_at']);
            $table->index(['related_type', 'related_id']);
            $table->index('auto_key');
        });

        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('type', 48);
            $table->string('recipient_type', 16); // user | customer
            $table->string('recipient_id', 26);
            $table->string('title', 255);
            $table->text('body');
            $table->string('link', 255)->nullable();
            $table->string('dedupe_key', 191);
            $table->jsonb('payload')->default('{}');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('dispatched_at')->nullable();

            $table->unique(['recipient_type', 'recipient_id', 'dedupe_key']);
            $table->index(['dispatched_at', 'created_at']);
            $table->index('type');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_status_check CHECK (status IN ('open','in_progress','done','cancelled'))");
            DB::statement("ALTER TABLE tasks ADD CONSTRAINT tasks_priority_check CHECK (priority IN ('low','normal','high','urgent'))");
            DB::statement("CREATE UNIQUE INDEX tasks_one_open_per_auto_key ON tasks (auto_key) WHERE auto_key IS NOT NULL AND status IN ('open','in_progress')");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
        Schema::dropIfExists('tasks');
    }
};
