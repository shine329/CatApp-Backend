<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M0 left `users.partner_id` without a foreign key because service partners
 * did not exist yet (spec § 5.1): partners cannot be deleted while users point
 * at them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'partner_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->foreign('partner_id', 'users_partner_id_foreign')->references('id')->on('service_partners')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'partner_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign('users_partner_id_foreign');
        });
    }
};
