<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `users.session_generation`: a console session remembers the value at sign-in
 * and stops working once it changes. Bumping it revokes every session of the
 * user whatever the session driver (password reset, MFA reset, partner
 * suspension), on top of deleting the rows of the database driver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedInteger('session_generation')->default(0)->after('last_active_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('session_generation');
        });
    }
};
