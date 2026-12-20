<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reviews (M3 spec § 2.4): one per booking, written by the customer or
 * recorded by staff (`recorded_by_id`). Ratings 1–5; care fields are never
 * shown to partners.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('booking_id')->unique()->constrained('bookings')->restrictOnDelete();
            $table->foreignUlid('partner_id')->constrained('service_partners')->restrictOnDelete();
            $table->foreignUlid('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignUlid('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('source', 16);
            $table->unsignedSmallInteger('rating');
            $table->text('text')->default('');
            $table->unsignedSmallInteger('quality')->nullable();
            $table->unsignedSmallInteger('punctuality')->nullable();
            $table->unsignedSmallInteger('communication')->nullable();
            $table->unsignedSmallInteger('overall_experience')->nullable();
            $table->jsonb('photo_attachment_ids')->default('[]');
            $table->unsignedSmallInteger('care_rating')->nullable();
            $table->text('care_comment')->nullable();
            $table->boolean('verified')->default(true);
            $table->foreignUlid('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('partner_id');
            $table->index('event_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE reviews ADD CONSTRAINT reviews_source_check CHECK (source IN ('customer','staff'))");
            DB::statement('ALTER TABLE reviews ADD CONSTRAINT reviews_rating_check CHECK (rating BETWEEN 1 AND 5)');
            DB::statement('ALTER TABLE reviews ADD CONSTRAINT reviews_sub_ratings_check CHECK ('
                .'(quality IS NULL OR quality BETWEEN 1 AND 5) AND (punctuality IS NULL OR punctuality BETWEEN 1 AND 5) AND '
                .'(communication IS NULL OR communication BETWEEN 1 AND 5) AND (overall_experience IS NULL OR overall_experience BETWEEN 1 AND 5) AND '
                .'(care_rating IS NULL OR care_rating BETWEEN 1 AND 5))');
            DB::statement('ALTER TABLE reviews ADD CONSTRAINT reviews_text_check CHECK (char_length(text) <= 2000)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
