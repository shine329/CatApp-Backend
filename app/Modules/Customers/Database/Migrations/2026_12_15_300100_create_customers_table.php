<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM customer records (M1 spec § 4.1, design § 6.1). A record may exist
 * before the customer installs the app; it links to `customer_accounts` by
 * the phone blind index (same key as `customer_accounts.phone_hash`).
 *
 * Phone and email are encrypted at rest; `phone_hash` / `email_hash` are
 * keyed blind indexes for lookups. One live (non-merged) record per phone is
 * enforced by a partial unique index on PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('reference', 24)->unique();
            $table->foreignUlid('account_id')->nullable()->unique()->constrained('customer_accounts')->nullOnDelete();
            $table->string('name', 120);
            $table->text('phone_e164');
            $table->string('phone_hash', 64);
            $table->char('phone_last4', 4);
            $table->text('email')->nullable();
            $table->string('email_hash', 64)->nullable()->index();
            $table->string('city', 120);
            $table->string('lead_source', 16);
            $table->string('status', 16)->default('lead');
            $table->foreignUlid('assigned_executive_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('preferences')->default('[]');
            $table->ulid('merged_into_id')->nullable()->index();
            $table->foreignUlid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_interaction_at')->nullable();
            $table->string('language', 2)->default('en');
            $table->foreignUlid('photo_attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
            $table->jsonb('app_notification_preferences')->nullable();
            $table->timestamp('deletion_requested_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index('phone_last4');
            $table->index(['status', 'last_interaction_at']);
            $table->index('lead_source');
            $table->index('assigned_executive_id');
        });

        // Self-reference added after the primary key exists.
        Schema::table('customers', function (Blueprint $table): void {
            $table->foreign('merged_into_id')->references('id')->on('customers')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX customers_phone_hash_live_unique ON customers (phone_hash) WHERE status <> 'merged'");
            DB::statement('CREATE INDEX customers_lower_name_index ON customers (lower(name))');
            DB::statement('CREATE INDEX customers_lower_city_index ON customers (lower(city))');
            DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_status_check CHECK (status IN ('lead', 'active', 'inactive', 'merged'))");
            DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_lead_source_check CHECK (lead_source IN ('mobile_app', 'phone', 'whatsapp', 'instagram', 'website', 'referral', 'walk_in', 'other'))");
            DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_language_check CHECK (language IN ('en', 'ml', 'hi'))");
            DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_merged_check CHECK ((status = 'merged') = (merged_into_id IS NOT NULL))");
            DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_not_merged_into_self CHECK (merged_into_id IS NULL OR merged_into_id <> id)');
        } else {
            Schema::table('customers', function (Blueprint $table): void {
                $table->index('phone_hash');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
