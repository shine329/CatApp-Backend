<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Event types customers choose from (spec § 2.1). Keyed by slug, not ULID:
 * both apps, the seed and form keys use slugs (`wedding`, `birthday`).
 * Customer-visible text is jsonb `{"en": "…"}` (design § 6.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_categories', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->jsonb('name');
            $table->jsonb('description');
            $table->text('cover_image_url')->default('');
            $table->string('icon_key', 64)->default('event');
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            // The "Other / custom event" option (mobile `isCustom`).
            $table->boolean('is_custom')->default(false);
            // Event-level questions: form_schemas.schema_key (several versions per key, so no FK).
            $table->string('questions_schema_key', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_categories');
    }
};
