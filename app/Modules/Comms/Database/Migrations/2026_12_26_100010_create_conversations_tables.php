<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Conversations (M4a, design § 6.6). `thread_key` makes "get or create" safe:
 * one conversation per customer event, per customer without an event, and per
 * partner + event + service request. Messages are numbered (`seq`) under a
 * lock on their conversation; each side keeps the last number it has read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('channel', 16);
            $table->string('thread_key', 120)->unique();
            $table->foreignUlid('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignUlid('partner_id')->nullable()->constrained('service_partners')->restrictOnDelete();
            $table->foreignUlid('event_id')->nullable()->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('service_request_id')->nullable()->constrained('service_requests')->nullOnDelete();
            // null = the event's executive looks after it.
            $table->foreignUlid('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('opened_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('open');
            $table->unsignedInteger('last_seq')->default(0);
            $table->unsignedInteger('staff_read_seq')->default(0);
            $table->unsignedInteger('customer_read_seq')->default(0);
            $table->unsignedInteger('partner_read_seq')->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->string('last_message_preview', 160)->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'last_message_at']);
            $table->index(['partner_id', 'last_message_at']);
            $table->index('event_id');
            $table->index('assignee_id');
        });

        Schema::create('messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->string('kind', 16)->default('message');
            // The app's message kinds: quotationClarification, complaint, …
            $table->string('topic', 32)->default('text');
            $table->string('sender_kind', 16);
            $table->string('sender_id', 26)->nullable();
            $table->string('sender_name', 160);
            $table->text('text');
            $table->string('channel', 16)->default('in_app');
            $table->string('client_id', 64)->nullable();
            $table->timestamp('sent_at');

            $table->unique(['conversation_id', 'seq']);
            $table->unique(['conversation_id', 'sender_kind', 'client_id']);
        });

        Schema::create('message_attachments', function (Blueprint $table): void {
            $table->foreignUlid('message_id')->constrained('messages')->cascadeOnDelete();
            $table->foreignUlid('attachment_id')->constrained('attachments')->restrictOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->primary(['message_id', 'attachment_id']);
            $table->index('attachment_id');
        });

        Schema::create('message_templates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 80);
            $table->string('channel', 16)->default('any');
            $table->text('body');
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_party_check CHECK ((channel = 'customer' AND customer_id IS NOT NULL AND partner_id IS NULL) OR (channel = 'partner' AND partner_id IS NOT NULL AND customer_id IS NULL))");
            DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_status_check CHECK (status IN ('open','waiting','closed'))");
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_kind_check CHECK (kind IN ('message','internal_note','call_log','system'))");
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_sender_check CHECK (sender_kind IN ('staff','customer','partner','system'))");
            DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_check CHECK (channel IN ('in_app','whatsapp_manual','email_manual','phone'))");
        }

        // Starter replies; staff can edit them (`PUT /admin/message-templates/{id}`).
        $now = Carbon::now();
        foreach ([
            ['Requirement check-in', 'customer', 'Hi {name}, this is {executive} from CatApp. I have a few quick questions about {event} so we can get accurate quotations.'],
            ['Quotations ready', 'customer', 'Hi {name}, quotations for {event} are ready in the app. Happy to walk you through the options.'],
            ['Quotation follow-up', 'partner', 'Hi {partner}, could you share your quotation for {reference}? The customer is keen to finalise.'],
            ['Booking reconfirmation', 'partner', 'Hi {partner}, please reconfirm your availability for {reference}.'],
            ['Thank you', 'any', 'Thank you for choosing CatApp! We would love your feedback on the event.'],
        ] as [$name, $channel, $body]) {
            DB::table('message_templates')->insert(['id' => (string) Str::ulid(), 'name' => $name, 'channel' => $channel, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('message_attachments');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
