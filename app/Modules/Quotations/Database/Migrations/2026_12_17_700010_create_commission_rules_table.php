<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission rules (M2 spec § 1.2, § 3.3): default, per service category or
 * per partner; percentage (basis points, 0–50 %) or fixed fee (paise).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope', 24);
            $table->string('service_category_id', 64)->nullable();
            $table->foreign('service_category_id')->references('id')->on('service_categories')->restrictOnDelete();
            $table->foreignUlid('partner_id')->nullable()->constrained('service_partners')->restrictOnDelete();
            $table->string('model', 16);
            $table->integer('rate_bp')->nullable();
            $table->bigInteger('fixed_fee')->nullable();
            $table->boolean('active')->default(true);
            $table->date('effective_from');
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['scope', 'active', 'effective_from']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_scope_check CHECK (scope IN ('default','service_category','partner'))");
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_model_check CHECK (model IN ('percentage','fixed_fee'))");
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_rate_check CHECK (model <> 'percentage' OR (rate_bp IS NOT NULL AND rate_bp BETWEEN 0 AND 5000))");
            DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_fixed_fee_check CHECK (model <> 'fixed_fee' OR (fixed_fee IS NOT NULL AND fixed_fee >= 0))");
            DB::statement(<<<'SQL'
                ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_target_check CHECK (
                    (scope = 'default' AND service_category_id IS NULL AND partner_id IS NULL)
                    OR (scope = 'service_category' AND service_category_id IS NOT NULL AND partner_id IS NULL)
                    OR (scope = 'partner' AND partner_id IS NOT NULL AND service_category_id IS NULL)
                )
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_rules');
    }
};
