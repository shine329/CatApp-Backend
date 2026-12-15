<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission agreements (latest by `effective_from` is current) and the
 * availability calendar, read by the M1 eligibility preview; its endpoints
 * arrive with M2 (spec § 0, § 5.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_agreements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->string('model', 16);
            $table->unsignedInteger('rate_bp')->nullable();
            $table->unsignedBigInteger('fixed_fee')->nullable(); // paise
            $table->string('notes', 1000)->nullable();
            $table->date('effective_from');
            $table->timestamps();
            $table->index(['partner_id', 'effective_from']);
        });

        Schema::create('partner_availability', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('partner_id')->constrained('service_partners')->cascadeOnDelete();
            $table->date('date');
            $table->string('kind', 16);
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->timestamps();
            $table->unique(['partner_id', 'date']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE commission_agreements ADD CONSTRAINT commission_agreements_model_check CHECK ((model = 'percentage' AND rate_bp IS NOT NULL AND rate_bp <= 10000) OR (model = 'fixed_fee' AND fixed_fee IS NOT NULL))");
            DB::statement("ALTER TABLE partner_availability ADD CONSTRAINT partner_availability_kind_check CHECK (kind IN ('blocked','partial','capacity'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_availability');
        Schema::dropIfExists('commission_agreements');
    }
};
