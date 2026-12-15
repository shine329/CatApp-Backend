<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer-facing content (spec § 3.1): home screen blocks, inspiration
 * gallery and FAQs. Customer-visible text is jsonb `{"en": "…"}`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_content_blocks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 32);
            $table->jsonb('title');
            // featured_events / featured_services: comma list of category ids.
            $table->jsonb('body')->nullable();
            $table->text('image_url')->nullable();
            $table->string('link_target', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
        });

        Schema::create('inspiration_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->jsonb('title');
            $table->jsonb('description');
            $table->text('image_url');
            $table->string('category', 120)->default('');
            $table->jsonb('tags');
            $table->jsonb('service_category_ids');
            $table->jsonb('event_category_ids');
            $table->boolean('published')->default(true);
            $table->boolean('featured')->default(false);
            $table->integer('sort_order')->default(0);
            // Licence or source of the image (required).
            $table->string('credit', 500);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['published', 'featured', 'sort_order']);
        });

        Schema::create('faqs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->jsonb('question');
            $table->jsonb('answer');
            $table->string('topic', 120)->default('General');
            $table->integer('sort_order')->default(0);
            $table->boolean('published')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['published', 'topic', 'sort_order']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE home_content_blocks ADD CONSTRAINT home_content_blocks_kind_check CHECK (kind IN ('hero_banner', 'featured_events', 'featured_services', 'inspiration', 'promotion', 'care_info', 'announcement'))");
            DB::statement('ALTER TABLE home_content_blocks ADD CONSTRAINT home_content_blocks_dates_check CHECK (starts_on IS NULL OR ends_on IS NULL OR ends_on >= starts_on)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('inspiration_items');
        Schema::dropIfExists('home_content_blocks');
    }
};
