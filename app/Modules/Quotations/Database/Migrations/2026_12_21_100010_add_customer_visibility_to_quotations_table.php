<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3b § A1: staff can hide a quotation from the customer, and the first time
 * a quotation becomes customer-visible is recorded (partner email, once).
 * Nullable columns only: no table rewrite on PostgreSQL.
 *
 * Quotations already approved before this change count as shown (their
 * partners were told "shortlisted" in M2), so no partner email is sent for
 * them retroactively.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table): void {
            $table->timestamp('customer_hidden_at')->nullable();
            $table->foreignUlid('customer_hidden_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('customer_hidden_reason')->nullable();
            $table->timestamp('customer_first_shown_at')->nullable();
        });

        DB::table('quotations')
            ->where('status', 'approved')
            ->whereNull('customer_first_shown_at')
            ->update(['customer_first_shown_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_hidden_by_id');
            $table->dropColumn(['customer_hidden_at', 'customer_hidden_reason', 'customer_first_shown_at']);
        });
    }
};
