<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Service partners (M1 spec § 5.1, design § 6.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_partners', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 32)->unique();
            $table->string('business_name', 160);
            $table->string('contact_name', 160);
            // E.164; partner contact details are business data, stored plain (spec § 1.5).
            $table->string('phone', 20);
            // Stored lower-case, so a plain unique index is case-insensitive.
            $table->string('email', 255)->unique();
            $table->string('city', 120);
            $table->text('address')->default('');
            // [{ city, radiusKm }]
            $table->jsonb('service_areas')->default('[]');
            $table->string('verification_status', 16)->default('applied');
            $table->string('account_status', 16)->default('pending');
            $table->text('description')->default('');
            $table->unsignedSmallInteger('years_of_experience')->nullable();
            $table->unsignedSmallInteger('daily_capacity')->default(1);
            // Encrypted cast; the API only says whether it is on file.
            $table->text('bank_details')->nullable();
            $table->string('source', 24);
            $table->foreignUlid('relationship_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('logo_color', 16);
            $table->decimal('rating_avg', 2, 1)->nullable();
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('business_name');
            $table->index('city');
            $table->index(['verification_status', 'account_status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE service_partners ADD CONSTRAINT service_partners_verification_check CHECK (verification_status IN ('applied','under_review','info_requested','verified','rejected'))");
            DB::statement("ALTER TABLE service_partners ADD CONSTRAINT service_partners_account_check CHECK (account_status IN ('pending','active','suspended'))");
            DB::statement("ALTER TABLE service_partners ADD CONSTRAINT service_partners_source_check CHECK (source IN ('self_registration','admin_created'))");
            DB::statement('ALTER TABLE service_partners ADD CONSTRAINT service_partners_capacity_check CHECK (daily_capacity BETWEEN 1 AND 50)');
            DB::statement('ALTER TABLE service_partners ADD CONSTRAINT service_partners_email_lower_check CHECK (email = lower(email))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_partners');
    }
};
