<?php

declare(strict_types=1);

use App\Modules\Bookings\Models\Booking;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * M3 WP-B (partner bookings) test helpers. Prefix `bookingsPartner*`.
 */

/** The first partner user of the booking's partner. */
function bookingsPartnerUser(Booking $booking): User
{
    return sourcingPartnerUser($booking->partner()->firstOrFail());
}

/** Sends a `/partner` request as `$user` (guards reset first). */
function bookingsPartner(User $user, string $method, string $uri, array $data = [], array $headers = []): TestResponse
{
    forgetGuards();

    return test()->actingAs($user, 'partner')->json($method, '/api/v1/partner'.$uri, $data, $headers);
}

/** A partner booking write with the booking's current version (+ an Idempotency-Key). */
function bookingsPartnerPost(Booking $booking, string $action, array $data, ?User $user = null): TestResponse
{
    $headers = ['If-Unmodified-Since-Version' => (string) $booking->refresh()->version, 'Idempotency-Key' => (string) Str::uuid()];

    return bookingsPartner($user ?? bookingsPartnerUser($booking), 'POST', "/bookings/{$booking->id}/{$action}", $data, $headers);
}

/** The activity entry about a subject with this title, or null (rows of one transaction share `created_at`). */
function bookingsPartnerActivity(string $subjectId, string $title): ?object
{
    return DB::table('activity_entries')->where('subject_id', $subjectId)->where('title', $title)->first();
}
