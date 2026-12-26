<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The customer app's notification list reads `outbox_events`. Rows recorded
 * before the list existed start as read, so nobody opens the app to a pile
 * of old "unread" news.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->timestamp('read_at')->nullable();
            $table->index(['recipient_type', 'recipient_id', 'created_at'], 'outbox_events_inbox_index');
        });
        DB::table('outbox_events')->where('recipient_type', 'customer')->update(['read_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex('outbox_events_inbox_index');
            $table->dropColumn('read_at');
        });
    }
};
