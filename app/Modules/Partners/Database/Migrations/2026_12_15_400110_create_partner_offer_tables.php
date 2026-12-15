<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a partner offers: services, packages and portfolio (spec § 5.1). */
return new class extends Migration
{
    public function up(): void
    {
        $catalog = Schema::hasTable('service_categories');

        Schema::create('partner_services', function (Blueprint $table) use ($catalog): void {
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->string('service_category_id', 64);
            $table->unsignedBigInteger('starting_price')->nullable(); // paise
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->primary(['partner_id', 'service_category_id']);
            $table->index('service_category_id');
            if ($catalog) {
                $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            }
        });

        Schema::create('partner_packages', function (Blueprint $table) use ($catalog): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->string('service_category_id', 64);
            $table->string('name', 160);
            $table->text('description')->default('');
            $table->unsignedBigInteger('starting_price')->nullable(); // paise
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['partner_id', 'sort_order']);
            if ($catalog) {
                $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            }
        });

        Schema::create('partner_portfolio_items', function (Blueprint $table) use ($catalog): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->foreignUlid('attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
            $table->text('image_url');
            $table->string('caption', 500)->nullable();
            $table->string('service_category_id', 64)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['partner_id', 'sort_order']);
            if ($catalog) {
                $table->foreign('service_category_id')->references('id')->on('service_categories')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_portfolio_items');
        Schema::dropIfExists('partner_packages');
        Schema::dropIfExists('partner_services');
    }
};
