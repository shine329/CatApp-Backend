<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use Illuminate\Support\Facades\DB;

// M3 spec § 4.2: GET /partner/bookings and /partner/bookings/{id}; redaction per digest § 4.3.

/** Every key anywhere in a JSON tree. */
function bookingsPartnerKeys(mixed $data): array
{
    $keys = [];
    $walk = function (mixed $node) use (&$walk, &$keys): void {
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                if (is_string($k)) {
                    $keys[$k] = true;
                }
                $walk($v);
            }
        }
    };
    $walk($data);

    return array_keys($keys);
}

it('lists only the partner\'s own bookings as partner rows', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['date' => eventsDate(20), 'location' => 'Le Meridien, Marine Drive, Kochi']);
    $cat = $s['bookings']['catering'];
    $user = bookingsPartnerUser($cat);

    $rows = bookingsPartner($user, 'GET', '/bookings')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'id' => $cat->id,
            'reference' => $cat->reference,
            'eventId' => $s['event']->id,
            'eventReference' => $s['event']->reference,
            'eventName' => 'Wedding · '.$s['event']->reference,
            'customerName' => 'CatApp customer',
            'serviceCategoryId' => 'catering',
            'serviceName' => 'Catering',
            'partnerId' => $s['partners']['catering']->id,
            'serviceDate' => eventsDate(20),
            'location' => 'Kochi',
            'agreedAmount' => 9_450_000,
            'partnerPayable' => 9_450_000,
            'status' => 'confirmation_pending',
            'partnerReconfirmed' => false,
            'version' => 1,
        ])
        ->and($rows[0]['executive']['id'])->toBe($s['executive']->id)
        ->and($rows[0])->not->toHaveKeys(['margin', 'advanceRequired', 'amountPaid', 'outstanding']);
});

it('filters upcoming and past bookings by status and date', function () {
    $a = bookingsAccepted(['catering'], ['date' => eventsDate(10)]);
    $upcoming = $a['bookings']['catering'];
    $partner = $a['partners']['catering'];
    $user = bookingsPartnerUser($upcoming);

    // More bookings of the same partner: completed, cancelled, dated yesterday, undated.
    $mk = function (string $date) use ($partner) {
        $s = bookingsAccepted(['catering'], ['date' => $date]);
        $b = $s['bookings']['catering'];
        $b->forceFill(['partner_id' => $partner->id])->save();

        return $b->refresh();
    };
    $completed = bookingsAt($mk(eventsDate(5)), BookingStatus::Completed);
    $cancelled = bookingsAt($mk(eventsDate(6)), BookingStatus::Cancelled);
    $yesterday = $mk(eventsDate(-1));
    $undated = $mk(eventsDate(3));
    $undated->forceFill(['service_date' => null])->save();

    $ids = fn (string $filter): array => collect(bookingsPartner($user, 'GET', '/bookings?filter='.$filter)->assertOk()->json('data'))->pluck('id')->all();

    // Upcoming: active and undated or today+; dated first by date, undated last.
    expect($ids('upcoming'))->toBe([$upcoming->id, $undated->id])
        ->and($ids('past'))->toBe([$yesterday->id, $completed->id, $cancelled->id])
        ->and($ids('all'))->toBe([$yesterday->id, $completed->id, $cancelled->id, $upcoming->id, $undated->id])
        ->and(collect(bookingsPartner($user, 'GET', '/bookings')->json('data'))->pluck('id')->all())->toHaveCount(5);

    bookingsPartner($user, 'GET', '/bookings?filter=soon')->assertUnprocessable()->assertJsonPath('errors.filter.0', 'Choose upcoming, past or all');
});

it('hides other partners\' bookings behind 404 and keeps staff out', function () {
    $s = bookingsAccepted(['catering']);
    $b = $s['bookings']['catering'];
    $other = sourcingPartnerUser(sourcingPartner('catering'));

    expect(bookingsPartner($other, 'GET', '/bookings')->assertOk()->json('data'))->toBe([]);
    bookingsPartner($other, 'GET', "/bookings/{$b->id}")->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    bookingsPartner($other, 'GET', '/bookings/not-an-id')->assertNotFound();
    foreach (['confirm' => ['available' => true], 'progress' => ['status' => 'preparation'], 'schedule-change' => ['message' => 'Move it']] as $action => $body) {
        bookingsPartnerPost($b, $action, $body, $other)->assertNotFound()->assertJsonPath('message', 'Booking not found.');
    }

    forgetGuards();
    $this->actingAs(staffUser(), 'partner')->getJson('/api/v1/partner/bookings')->assertForbidden();
    forgetGuards();
    $this->actingAs($s['ops'], 'staff')->getJson("/api/v1/partner/bookings/{$b->id}")->assertUnauthorized();
});

it('shows the partner a redacted booking detail before confirmation', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(20), 'location' => 'Le Meridien, Marine Drive, Kochi']);
    DB::table('events')->where('id', $s['event']->id)->update(['venue_name' => 'Secret Hall']);
    $b = $s['bookings']['catering'];
    $user = bookingsPartnerUser($b);

    $d = bookingsPartner($user, 'GET', "/bookings/{$b->id}")->assertOk()->json('data');

    expect($d['booking'])->toMatchArray([
        'id' => $b->id,
        'reference' => $b->reference,
        'agreedAmount' => 9_450_000,
        'partnerPayable' => 9_450_000,
        'location' => 'Kochi',
        'status' => 'confirmation_pending',
        'partnerAvailabilityReconfirmed' => false,
    ])
        ->and($d['booking'])->not->toHaveKeys(['margin', 'customerId', 'disputeReason'])
        ->and($d['event'])->toMatchArray(['id' => $s['event']->id, 'name' => 'Wedding · '.$s['event']->reference, 'location' => 'Kochi', 'guestCount' => 250])
        ->and($d['event'])->not->toHaveKey('venueName')
        ->and($d['customer'])->toBe(['id' => '', 'name' => "CatApp customer ({$s['event']->reference})"])
        ->and($d['partner']['id'])->toBe($s['partners']['catering']->id)
        ->and($d['permissions'])->toBe(['confirm' => false, 'manage' => false, 'seeFinance' => true])
        ->and($d['coordinator'])->toBe(['name' => $s['executive']->name])
        ->and($d['row']['location'])->toBe('Kochi')
        ->and($d['quotationVersion']['version'])->toBe($b->quotation_version)
        ->and($d['serviceRequirements'])->toHaveKeys(['answers', 'notes', 'schema'])
        ->and($d['conflict'])->toBeNull()
        ->and($d['review'])->toBeNull()
        ->and($d)->not->toHaveKeys(['changeRequests', 'payments', 'settlement', 'refunds']);

    // The created revision: summary and figures redacted, author hidden.
    $created = $d['booking']['revisions'][0];
    expect($created['kind'])->toBe('created')
        ->and($created['summary'])->toBe('Booking created')
        ->and($created['byName'])->toBe('CatApp')
        ->and($created)->not->toHaveKeys(['byId', 'reason'])
        ->and($created['after'] ?? [])->not->toHaveKey('agreedAmount');

    // Nothing in the payload carries the customer's identity, contact or CatApp's margin.
    $json = json_encode($d);
    expect($json)->not->toContain($s['customer']->name)
        ->and($json)->not->toContain('Secret Hall')
        ->and($json)->not->toContain('Marine Drive')
        ->and($json)->not->toContain('10584000');
    if ($s['customer']->phone_e164 !== null) {
        expect($json)->not->toContain($s['customer']->phone_e164);
    }
    expect(bookingsPartnerKeys($d))->not->toContain('margin')
        ->and(bookingsPartnerKeys($d))->not->toContain('customerPhone')
        ->and(bookingsPartnerKeys($d))->not->toContain('customerEmail');
});

it('reveals the exact location once the booking is confirmed', function () {
    $s = bookingsAccepted(['catering'], ['location' => 'Le Meridien, Marine Drive, Kochi']);
    DB::table('events')->where('id', $s['event']->id)->update(['venue_name' => 'Secret Hall']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $user = bookingsPartnerUser($b);

    $d = bookingsPartner($user, 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($d['booking']['location'])->toBe($b->location)
        ->and($d['row']['location'])->toBe($b->location)
        ->and($d['event']['location'])->toBe('Le Meridien, Marine Drive, Kochi')
        ->and($d['event']['venueName'])->toBe('Secret Hall');
});

it('redacts revisions, the cancellation reason and the review', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    $user = bookingsPartnerUser($b);
    $staff = BookingActor::staff($s['ops']);

    BookingEffects::revision($b, RevisionKind::ScopeChange, 'Scope changed (+₹1,000)', ['agreedAmount' => 1, 'scope' => ['a']], ['agreedAmount' => 2, 'amountDelta' => 1, 'scope' => ['b'], 'partnerPayable' => 5], $staff, 'Customer wants more');
    BookingEffects::revision($b, RevisionKind::PartnerReplaced, 'Partner replaced: A → B', ['partnerId' => 'x', 'partnerPayable' => 1], ['partnerId' => 'y', 'partnerPayable' => 2], $staff, 'Old partner unwell');
    BookingEffects::revision($b, RevisionKind::Status, 'confirmed → cancellation requested', ['status' => 'confirmed'], ['status' => 'cancellation_requested'], BookingActor::customer($s['customer']), 'customer request: my phone is 98765');
    BookingEffects::revision($b, RevisionKind::Status, 'confirmed → preparation', ['status' => 'confirmed'], ['status' => 'preparation'], BookingActor::partner($user), 'Prep started');
    BookingEffects::revision($b, RevisionKind::Reschedule, 'Rescheduled to 2027-01-10', null, ['serviceDate' => '2027-01-10'], $staff, 'Venue change');
    $b->forceFill(['cancellation_reason' => 'customer: personal reasons', 'dispute_reason' => 'Late'])->save();
    Review::query()->create([
        'booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id,
        'source' => ReviewSource::Customer, 'rating' => 4, 'text' => 'Lovely food', 'care_rating' => 2, 'care_comment' => 'Care was slow',
        'photo_attachment_ids' => [], 'verified' => true,
    ]);

    $d = bookingsPartner($user, 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    $revs = collect($d['booking']['revisions'])->keyBy('summary');

    expect($revs['Scope changed']['before'])->toBe(['scope' => ['a']])
        ->and($revs['Scope changed']['after'])->toBe(['scope' => ['b'], 'partnerPayable' => 5])
        ->and($revs['Scope changed'])->not->toHaveKey('reason')
        ->and($revs['Partner changed'])->not->toHaveKeys(['before', 'after', 'reason'])
        ->and($revs['confirmed → cancellation requested'])->not->toHaveKey('reason')
        ->and($revs['confirmed → cancellation requested']['byName'])->toBe('CatApp')
        ->and($revs['confirmed → preparation']['byName'])->toBe($user->name)
        ->and($revs['confirmed → preparation']['byId'])->toBe($user->id)
        ->and($revs['confirmed → preparation']['reason'])->toBe('Prep started')
        ->and($revs['Rescheduled to 2027-01-10']['reason'])->toBe('Venue change')
        ->and($d['booking']['cancellationReason'])->toBe('Cancellation requested')
        ->and($d['booking'])->not->toHaveKey('disputeReason')
        ->and($d['review'])->toMatchArray(['rating' => 4, 'text' => 'Lovely food', 'verified' => true])
        ->and($d['review'])->not->toHaveKeys(['careRating', 'careComment', 'customerName', 'customerId']);

    $json = json_encode($d);
    expect($json)->not->toContain('Customer wants more')
        ->and($json)->not->toContain('Old partner unwell')
        ->and($json)->not->toContain('98765')
        ->and($json)->not->toContain('personal reasons')
        ->and($json)->not->toContain('Care was slow')
        ->and($json)->not->toContain($s['customer']->name);
});

it('shows a capacity conflict on the partner detail', function () {
    $s = bookingsAccepted(['catering'], ['date' => eventsDate(12)]);
    $b = $s['bookings']['catering'];
    DB::table('service_partners')->where('id', $b->partner_id)->update(['daily_capacity' => 1]);
    $other = bookingsAccepted(['catering'], ['date' => eventsDate(12)])['bookings']['catering'];
    $other->forceFill(['partner_id' => $b->partner_id])->save();

    $d = bookingsPartner(bookingsPartnerUser($b), 'GET', "/bookings/{$b->id}")->assertOk()->json('data');
    expect($d['conflict'])->toBe('The partner already has 1 booking(s) on this date (capacity 1).');
});
