<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer change requests on a booking (M3 spec § 2.3, § 5): staff review
 * each one (decision U5). At most one open (submitted | in review) request
 * per booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_change_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->foreignUlid('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('type', 16);
            $table->text('message');
            $table->string('status', 16)->default('submitted');
            $table->text('response')->nullable();
            $table->foreignUlid('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'created_at']);
            $table->index('status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE booking_change_requests ADD CONSTRAINT booking_change_requests_type_check CHECK (type IN ('modification','cancellation'))");
            DB::statement("ALTER TABLE booking_change_requests ADD CONSTRAINT booking_change_requests_status_check CHECK (status IN ('submitted','in_review','approved','declined'))");
            DB::statement('ALTER TABLE booking_change_requests ADD CONSTRAINT booking_change_requests_message_check CHECK (char_length(message) BETWEEN 5 AND 1000)');
            DB::statement("CREATE UNIQUE INDEX booking_change_requests_one_open ON booking_change_requests (booking_id) WHERE status IN ('submitted','in_review')");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_change_requests');
    }
};
