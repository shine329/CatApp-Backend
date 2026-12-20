<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.2: /partner/availability bookings and checks, /partner/overview bookings, PartnerRow.activeBookings.

/** Moves a booking to `$partnerId` (another accepted proposal's booking reused as the partner's). */
function bookingsPartnerGive(Booking $booking, string $partnerId, ?BookingStatus $status = null): Booking
{
    $booking->forceFill(['partner_id' => $partnerId])->save();

    return $status !== null ? bookingsAt($booking->refresh(), $status) : $booking->refresh();
}

it('returns the partner\'s active bookings in the availability range as partner rows', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(10), 'location' => 'Le Meridien, Marine Drive, Kochi']);
    $b = $s['bookings']['catering'];
    $pid = $b->partner_id;
    $user = bookingsPartnerUser($b);
    $completed = bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(11)])['bookings']['catering'], $pid, BookingStatus::Completed);
    bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(12)])['bookings']['catering'], $pid, BookingStatus::Cancelled);
    $outside = bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(40)])['bookings']['catering'], $pid);

    $data = bookingsPartner($user, 'GET', '/availability?from='.eventsDate(0).'&to='.eventsDate(20))->assertOk()->json('data');
    expect(collect($data['bookings'])->pluck('id')->all())->toBe([$b->id])
        ->and($data['bookings'][0])->toMatchArray(['customerName' => 'CatApp customer', 'agreedAmount' => 9_450_000, 'location' => 'Kochi', 'serviceDate' => eventsDate(10)])
        ->and($data['bookings'][0])->not->toHaveKey('margin')
        ->and($data)->toHaveKeys(['marks', 'dailyCapacity']);
    expect(collect(bookingsPartner($user, 'GET', '/availability?from='.eventsDate(0).'&to='.eventsDate(60))->json('data.bookings'))->pluck('id')->all())
        ->toBe([$b->id, $outside->id])
        ->not->toContain($completed->id);
});

it('refuses blocking a date that has active bookings', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(10)]);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);

    bookingsPartner($user, 'PUT', '/availability/'.eventsDate(10), ['kind' => 'blocked'])->assertConflict()
        ->assertJsonPath('message', 'You have 1 booking(s) on '.eventsDate(10).'. Contact CatApp to change a confirmed booking instead of blocking the date.');

    // Completed and cancelled bookings do not hold the date.
    bookingsAt($b, BookingStatus::Cancelled);
    bookingsPartner($user, 'PUT', '/availability/'.eventsDate(10), ['kind' => 'blocked'])->assertNoContent();
});

it('refuses a capacity below the day\'s bookings', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(10)]);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);
    bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(10)])['bookings']['catering'], $b->partner_id, BookingStatus::Confirmed);

    bookingsPartner($user, 'PUT', '/availability/'.eventsDate(10), ['kind' => 'capacity', 'capacity' => 1])->assertUnprocessable()
        ->assertJsonPath('message', 'Capacity cannot be lower than your 2 booking(s) that day.')
        ->assertJsonPath('errors.capacity.0', 'Capacity cannot be lower than your 2 booking(s) that day.');
    bookingsPartner($user, 'PUT', '/availability/'.eventsDate(10), ['kind' => 'capacity', 'capacity' => 2])->assertNoContent();
    bookingsPartner($user, 'PUT', '/availability/'.eventsDate(11), ['kind' => 'blocked'])->assertNoContent();
});

it('shows upcoming bookings on the partner overview', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(10)]);
    $b = $s['bookings']['catering'];
    $pid = $b->partner_id;
    $user = bookingsPartnerUser($b);
    $later = [];
    foreach ([12, 13, 14, 15, 16] as $days) {
        $later[] = bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate($days)])['bookings']['catering'], $pid);
    }
    bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(5)])['bookings']['catering'], $pid, BookingStatus::Completed);
    bookingsPartnerGive(bookingsAccepted(['catering'], ['date' => eventsDate(-2)])['bookings']['catering'], $pid, BookingStatus::Confirmed);

    $o = bookingsPartner($user, 'GET', '/overview')->assertOk()->json('data');
    expect($o['counts']['upcomingBookings'])->toBe(6)
        ->and($o['outstandingSettlement'])->toBe(0)
        ->and(collect($o['upcoming'])->pluck('id')->all())->toBe([$b->id, $later[0]->id, $later[1]->id, $later[2]->id, $later[3]->id])
        ->and($o['upcoming'][0]['customerName'])->toBe('CatApp customer')
        ->and($o['upcoming'][0]['agreedAmount'])->toBe(9_450_000)
        ->and($o['upcoming'][0])->not->toHaveKey('margin');

    // A partner without bookings.
    $other = sourcingPartnerUser(sourcingPartner('catering'));
    $empty = bookingsPartner($other, 'GET', '/overview')->assertOk()->json('data');
    expect($empty['counts']['upcomingBookings'])->toBe(0)->and($empty['upcoming'])->toBe([]);
});

it('counts active bookings on the staff partner list', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    $cat = $s['bookings']['catering'];
    bookingsPartnerGive(bookingsAccepted(['catering'])['bookings']['catering'], $cat->partner_id, BookingStatus::Confirmed);
    bookingsPartnerGive(bookingsAccepted(['catering'])['bookings']['catering'], $cat->partner_id, BookingStatus::Completed);
    bookingsPartnerGive(bookingsAccepted(['catering'])['bookings']['catering'], $cat->partner_id, BookingStatus::Cancelled);

    forgetGuards();
    $rows = collect($this->actingAs($s['ops'], 'staff')->getJson('/api/v1/admin/partners?pageSize=100')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$cat->partner_id]['activeBookings'])->toBe(2)
        ->and($rows[$s['bookings']['photography']->partner_id]['activeBookings'])->toBe(1);
    expect(DB::table('bookings')->count())->toBe(5);

    // Sorting by activeBookings uses the live count.
    $sorted = $this->actingAs($s['ops'], 'staff')->getJson('/api/v1/admin/partners?sort=activeBookings&dir=desc&perPage=100')->assertOk()->json('data');
    expect($sorted[0]['id'])->toBe($cat->partner_id)
        ->and(array_column($sorted, 'activeBookings'))->toBe(collect(array_column($sorted, 'activeBookings'))->sortDesc()->values()->all());
});
