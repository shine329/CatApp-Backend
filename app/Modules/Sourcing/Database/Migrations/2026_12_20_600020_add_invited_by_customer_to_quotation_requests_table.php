<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers can invite partners from the app (`POST /app/service-requests/
 * {id}/invitations`). Those invitations have no staff `sent_by_id`; this
 * column records the customer instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotation_requests', function (Blueprint $table): void {
            $table->foreignUlid('invited_by_customer_id')->nullable()->after('sent_by_id')
                ->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotation_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('invited_by_customer_id');
        });
    }
};
