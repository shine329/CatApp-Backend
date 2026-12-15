<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Services customers request (catering, photography…), spec § 2.1, plus the
 * two link tables:
 *   event_category_services            ordered `recommendedServiceIds` of an event type
 *   service_category_event_categories  event types a service applies to (`eventCategoryIds`)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_categories', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->jsonb('name');
            $table->jsonb('description');
            $table->string('icon_key', 64)->default('service');
            $table->text('image_url')->default('');
            $table->string('parent_id', 64)->nullable();
            // form_schemas.schema_key; defaults to the category id.
            $table->string('form_schema_key', 64);
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
            $table->index('form_schema_key');
        });

        // Self-reference: added once the primary key exists.
        Schema::table('service_categories', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('service_categories')->restrictOnDelete();
        });

        Schema::create('event_category_services', function (Blueprint $table): void {
            $table->string('event_category_id', 64);
            $table->string('service_category_id', 64);
            $table->integer('sort_order')->default(0);
            $table->primary(['event_category_id', 'service_category_id']);

            $table->foreign('event_category_id')->references('id')->on('event_categories')->cascadeOnDelete();
            $table->foreign('service_category_id')->references('id')->on('service_categories')->cascadeOnDelete();
            $table->index('service_category_id');
        });

        Schema::create('service_category_event_categories', function (Blueprint $table): void {
            $table->string('service_category_id', 64);
            $table->string('event_category_id', 64);
            $table->primary(['service_category_id', 'event_category_id']);

            $table->foreign('service_category_id')->references('id')->on('service_categories')->cascadeOnDelete();
            $table->foreign('event_category_id')->references('id')->on('event_categories')->cascadeOnDelete();
            $table->index('event_category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_category_event_categories');
        Schema::dropIfExists('event_category_services');
        Schema::dropIfExists('service_categories');
    }
};
