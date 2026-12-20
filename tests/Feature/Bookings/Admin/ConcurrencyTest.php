<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use Illuminate\Support\Str;

// M3 spec § 4: `If-Unmodified-Since-Version` is required on every booking write.

dataset('booking writes', [
    'ask partner' => ['request-partner-confirmation', [], BookingStatus::ConfirmationPending],
    'partner answer' => ['partner-answer', ['available' => true], BookingStatus::ConfirmationPending],
    'confirm' => ['confirm', [], BookingStatus::ConfirmationPending],
    'status' => ['status', ['to' => 'preparation'], BookingStatus::Confirmed],
    'reschedule' => ['reschedule', ['date' => '2099-01-01', 'reason' => 'x'], BookingStatus::Confirmed],
    'replace partner' => ['replace-partner', ['partnerPayable' => 1, 'reason' => 'x'], BookingStatus::Confirmed],
    'scope' => ['scope', ['scope' => ['x'], 'amountDelta' => 0, 'reason' => 'x'], BookingStatus::Confirmed],
    'cancellation request' => ['cancellation-request', ['by' => 'catapp', 'reason' => 'x'], BookingStatus::Confirmed],
    'cancellation decision' => ['cancellation-decision', ['approve' => true, 'note' => 'x'], BookingStatus::CancellationRequested],
    'review' => ['review', ['rating' => 5], BookingStatus::Completed],
]);

it('refuses a stale or missing version', function (string $path, array $body, BookingStatus $status) {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], $status);
    if ($path === 'replace-partner') {
        $body['partnerId'] = sourcingPartner('catering')->id;
    }
    $version = $b->version;

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/{$path}", $body, ['If-Unmodified-Since-Version' => (string) ($version - 1), 'Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409)
        ->assertJsonPath('message', 'This record was changed by someone else. Reload it and try again.')
        ->assertJsonPath('currentVersion', $version);
    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/{$path}", $body)->assertStatus(428);

    $fresh = Booking::query()->findOrFail($b->id);
    expect($fresh->version)->toBe($version)
        ->and($fresh->status)->toBe($status)
        ->and($fresh->revisions()->count())->toBe($b->revisions()->count());
})->with('booking writes');

it('hides bookings outside the viewer scope before checking anything else', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $other = sourcingExecutive('Other Exec');

    bookingsAdmin($other, 'POST', "/bookings/{$b->id}/status", ['to' => 'completed'])->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    bookingsAdmin($s['ops'], 'POST', '/bookings/not-an-id/confirm', [], ['If-Unmodified-Since-Version' => '1'])->assertNotFound();
    bookingsAdmin(staffUser([]), 'POST', "/bookings/{$b->id}/confirm", [], bookingsVersion($b))->assertForbidden();
});
