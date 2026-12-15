<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff and partner console logins (design § 6.1). Customers sign in through
 * `customer_accounts` instead, so the guards never share a table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('name', 120);
            $table->string('title', 120)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('status', 16)->default('invited')->index();
            $table->string('workspace', 16)->index();
            // service_partners arrives in M1; the foreign key is added then.
            $table->ulid('partner_id')->nullable()->index();
            $table->string('avatar_color', 16)->default('#71717A');
            $table->text('mfa_secret')->nullable();
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->unsignedBigInteger('mfa_last_timestep')->nullable();
            $table->ulid('invited_by')->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->rememberToken();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('user_id', 26)->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
