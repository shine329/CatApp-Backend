<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile sign-in identity (design § 6.1). The phone is stored encrypted, with a
 * keyed blind-index hash for lookups. The CRM `customers` record arrives in M1
 * and links to this account by phone hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->text('phone_e164');
            $table->string('phone_hash', 64)->unique();
            $table->string('status', 16)->default('active');
            $table->timestamp('last_login_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_accounts');
    }
};
