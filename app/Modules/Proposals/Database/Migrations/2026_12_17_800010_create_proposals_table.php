<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Proposals (M2 spec § 1.3): the editable draft `ProposalVersion` plus the
 * approval record. Maker-checker (design § 6.5): the approver can never be
 * the requester; auto-approval below the threshold stores no approver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 40)->unique();
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('status', 32)->default('draft');
            $table->jsonb('draft');
            $table->unsignedInteger('draft_version')->default(1);
            $table->unsignedInteger('published_version')->nullable();
            $table->text('internal_notes')->default('');
            $table->timestamp('approval_requested_at')->nullable();
            $table->foreignUlid('approval_requested_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approval_decided_at')->nullable();
            $table->foreignUlid('approval_decided_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('approval_decision', 16)->nullable();
            $table->text('approval_note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['status', 'updated_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE proposals ADD CONSTRAINT proposals_status_check CHECK (status IN ('draft','pending_approval','approved','published','viewed','clarification_requested','modification_requested','partially_accepted','accepted','declined','expired','superseded','withdrawn'))");
            DB::statement("ALTER TABLE proposals ADD CONSTRAINT proposals_approval_decision_check CHECK (approval_decision IS NULL OR approval_decision IN ('approved','rejected','auto_approved'))");
            DB::statement('ALTER TABLE proposals ADD CONSTRAINT proposals_maker_checker CHECK (approval_decided_by_id IS NULL OR approval_decided_by_id <> approval_requested_by_id)');
            DB::statement('ALTER TABLE proposals ADD CONSTRAINT proposals_internal_notes_length CHECK (char_length(internal_notes) <= 10000)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proposals');
    }
};
