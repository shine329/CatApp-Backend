<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff-only notes on customers and partners (design § 6.1, M1 spec § 4.1).
 * Polymorphic by morph alias (`customer`, `service_partner`). Never exposed on
 * `/app` or `/partner`. Notes are not edited; `created_at` is the note time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_notes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('subject_type', 32);
            $table->string('subject_id', 26);
            $table->text('text');
            $table->foreignUlid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 120);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_notes');
    }
};
