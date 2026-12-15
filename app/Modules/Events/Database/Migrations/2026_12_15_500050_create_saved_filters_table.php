<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff list filters saved per user and screen (M1 spec § 6.1, console `SavedFilter`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_filters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('screen', 64);
            $table->string('name', 120);
            $table->jsonb('params')->default('{}');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'screen']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_filters');
    }
};
