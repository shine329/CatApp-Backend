<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing decisions (M2 spec § 1.2): the customer price of an approved
 * quotation version. Maker-checker for overrides is enforced here too
 * (design § 6.5, § 7): the checker can never be the maker.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_decisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->unsignedInteger('quotation_version');
            $table->bigInteger('partner_payable');
            $table->bigInteger('commission');
            $table->bigInteger('customer_price');
            $table->bigInteger('platform_revenue');
            $table->string('commission_source', 32);
            $table->foreignUlid('commission_rule_id')->nullable()->constrained('commission_rules')->nullOnDelete();
            $table->boolean('override')->default(false);
            $table->text('override_reason')->nullable();
            $table->string('status', 24);
            $table->foreignUlid('maker_id')->constrained('users')->restrictOnDelete();
            $table->string('maker_name', 160);
            $table->foreignUlid('checker_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decided_note')->nullable();
            $table->timestamps();

            $table->index(['quotation_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE pricing_decisions ADD CONSTRAINT pricing_decisions_amounts_check CHECK (partner_payable >= 0 AND customer_price >= 0)');
            DB::statement("ALTER TABLE pricing_decisions ADD CONSTRAINT pricing_decisions_source_check CHECK (commission_source IN ('booking_override','partner_agreement','service_category','default','none','manual'))");
            DB::statement("ALTER TABLE pricing_decisions ADD CONSTRAINT pricing_decisions_status_check CHECK (status IN ('active','pending_approval','rejected','replaced'))");
            DB::statement('ALTER TABLE pricing_decisions ADD CONSTRAINT pricing_decisions_maker_checker CHECK (checker_id IS NULL OR checker_id <> maker_id)');
            DB::statement("CREATE UNIQUE INDEX pricing_decisions_one_active ON pricing_decisions (quotation_id) WHERE status = 'active'");
            DB::statement("CREATE UNIQUE INDEX pricing_decisions_one_pending ON pricing_decisions (quotation_id) WHERE status = 'pending_approval'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_decisions');
    }
};
