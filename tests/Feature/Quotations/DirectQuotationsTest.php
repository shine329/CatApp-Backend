<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * M3b § A: customers see approved quotations in the app and accept one
 * directly; staff can hide / show a quotation.
 */

/** Keys the app must never receive (partner finance, pricing reasons, internal notes, partner contact). */
const QUOTATIONS_DIRECT_FORBIDDEN = [
    'partnerPayable', 'commission', 'margin', 'platformRevenue', 'overrideReason', 'override', 'reason',
    'negotiationNotes', 'notesToCatApp', 'internalNotes', 'reviewLog', 'pricing', 'commissionSource',
    'phone', 'contactPhone', 'email', 'contactName', 'address', 'items', 'charges', 'draft', 'versions',
];

beforeEach(function (): void {
    Mail::fake();
});

// ------------------------------------------------------------------ app reads

it('lists the customer-visible quotations of a service, cheapest first, customer-safe', function () {
    $s = quotationsDirectScene();

    $rows = eventsApp($s['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->assertOk()->json('data');

    expect(array_column($rows, 'id'))->toBe([$s['cheap']->id, $s['dear']->id])
        ->and($rows[0])->toMatchArray([
            'reference' => $s['cheap']->reference,
            'serviceRequestId' => $s['sr']->id,
            'serviceCategoryId' => 'catering',
            'version' => 1,
            'status' => 'available',
            'packageName' => 'Classic sadya',
            'summary' => 'Traditional Kerala vegetarian feast.',
            'inclusions' => ['Service staff'],
            'exclusions' => [],
            'terms' => ['Payment to CatApp', 'No outside food'],
            'cancellationTerms' => 'Free until 7 days before.',
            'price' => 9_408_000,
            'canAccept' => true,
            'optionalExtras' => [['id' => 'o1', 'title' => 'Dessert bar', 'description' => null, 'priceWithTax' => 118_000]],
        ])
        ->and($rows[0]['partner'])->toBe([
            'partnerId' => $s['cheapPartner']->id,
            'displayName' => 'Cheap Caterers',
            'logoUrl' => null,
            'verified' => true,
            'rating' => $rows[0]['partner']['rating'],
            'reviewCount' => 0,
        ])
        ->and($rows[1]['price'])->toBe(10_584_000)
        ->and($rows[0]['statusMessage'])->toStartWith('Valid until ')
        ->and(array_intersect(quotationsDirectKeys($rows), QUOTATIONS_DIRECT_FORBIDDEN))->toBe([])
        ->and(json_encode($rows))->not->toContain('INTERNAL')->not->toContain('9450000')->not->toContain('8400000');

    $detail = eventsApp($s['token'], 'GET', "/quotations/{$s['cheap']->id}")->assertOk()->json('data');
    expect($detail)->toBe($rows[0])
        ->and(array_intersect(quotationsDirectKeys($detail), QUOTATIONS_DIRECT_FORBIDDEN))->toBe([]);
});

it('hides quotations that break a visibility rule', function (Closure $break, string $reason) {
    $s = quotationsDirectScene();
    $break($s);

    $ids = array_column(eventsApp($s['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->assertOk()->json('data'), 'id');
    expect($ids)->not->toContain($s['cheap']->id)
        ->and(CustomerVisibility::reason($s['cheap']->refresh()))->toBe($reason);
    eventsApp($s['token'], 'GET', "/quotations/{$s['cheap']->id}")->assertNotFound();
})->with([
    'pending override' => [function (array $s): void {
        $maker = staffUser(['customer_care']);
        (new PricingDecision)->forceFill(['quotation_id' => $s['cheap']->id, 'quotation_version' => 1, 'partner_payable' => 8_400_000, 'commission' => 600_000, 'customer_price' => 9_000_000, 'platform_revenue' => 600_000, 'commission_source' => 'manual', 'override' => true, 'override_reason' => 'Deal', 'status' => PricingStatus::PendingApproval, 'maker_id' => $maker->id, 'maker_name' => $maker->name])->save();
    }, CustomerVisibility::PRICING_PENDING],
    'no active pricing' => [function (array $s): void {
        PricingDecision::query()->where('quotation_id', $s['cheap']->id)->update(['status' => PricingStatus::Replaced->value]);
    }, CustomerVisibility::PRICING_PENDING],
    'validity passed' => [function (array $s): void {
        $q = $s['cheap'];
        quotationsAddVersion($q, quotationsContent(['validUntil' => Carbon::now('Asia/Kolkata')->subDay()->toDateString()]));
        $q->refresh()->forceFill(['approved_version' => 2])->save();
        PricingDecision::query()->where('quotation_id', $q->id)->update(['quotation_version' => 2]);
    }, CustomerVisibility::EXPIRED],
    'revision in review' => [function (array $s): void {
        quotationsAddVersion($s['cheap'], quotationsContent(), QuotationVersionKind::PartnerRevision);
        $s['cheap']->refresh()->forceFill(['status' => QuotationStatus::Submitted])->save();
    }, CustomerVisibility::NOT_APPROVED],
    'hidden by staff' => [function (array $s): void {
        $s['cheap']->forceFill(['customer_hidden_at' => Carbon::now(), 'customer_hidden_reason' => 'Check menu'])->save();
    }, CustomerVisibility::HIDDEN_BY_STAFF],
    'service cancelled' => [function (array $s): void {
        $s['sr']->forceFill(['cancelled_at' => Carbon::now()])->save();
    }, CustomerVisibility::SERVICE_CANCELLED],
    'event cancelled' => [function (array $s): void {
        Event::query()->whereKey($s['event']->id)->update(['cancelled_at' => Carbon::now()]);
    }, CustomerVisibility::EVENT_CLOSED],
]);

it('keeps quotations of another customer out of reach', function () {
    $s = quotationsDirectScene();
    $other = sourcingAppCustomer('9876500000');

    eventsApp($other['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->assertNotFound()->assertJsonPath('message', 'Service request not found.');
    eventsApp($other['token'], 'GET', "/quotations/{$s['cheap']->id}")->assertNotFound()->assertJsonPath('message', 'Quotation not found.');
    quotationsDirectAccept($other['token'], $s['cheap'])->assertNotFound();
    expect(AcceptedLine::query()->count())->toBe(0);
});

it('counts visible quotations in the app event views', function () {
    $s = quotationsDirectScene();

    $summary = collect(eventsApp($s['token'], 'GET', '/events')->assertOk()->json('data'))->firstWhere('event.id', $s['event']->id);
    expect($summary['availableQuotationCount'])->toBe(2)
        ->and($summary['pendingActions'])->toBe(['Compare 2 quotations for Catering'])
        ->and($summary['serviceRequests'][0])->toMatchArray(['customerQuotationCount' => 2, 'statusMessage' => '2 quotations ready to compare.', 'acceptedQuotationId' => null]);

    $booking = quotationsDirectAccept($s['token'], $s['cheap'])->assertOk()->json('data.booking');

    $summary = collect(eventsApp($s['token'], 'GET', '/events')->assertOk()->json('data'))->firstWhere('event.id', $s['event']->id);
    expect($summary['availableQuotationCount'])->toBe(0)
        ->and($summary['pendingActions'])->toBe([])
        ->and($summary['serviceRequests'][0])->toMatchArray([
            'customerQuotationCount' => 0,
            'acceptedQuotationId' => $s['cheap']->id,
            'acceptedProposalId' => null,
            'bookingId' => $booking['id'],
            'status' => 'accepted_pending_confirmation',
            'statusMessage' => 'You accepted Classic sadya – awaiting confirmation.',
        ]);
});

// ------------------------------------------------------------------ accept

it('accepts a quotation directly: accepted line, booking, partner asked, competitors superseded', function () {
    $s = quotationsDirectScene();

    $res = quotationsDirectAccept($s['token'], $s['cheap'], ['optionalIds' => ['o1']])->assertOk();
    $booking = $res->json('data.booking');

    expect($booking)->toMatchArray([
        'serviceRequestId' => $s['sr']->id,
        'proposalId' => null,
        'source' => 'quotation',
        'agreedAmount' => 9_408_000 + 118_000,
        'status' => 'pending_confirmation',
        'packageName' => 'Classic sadya',
        'inclusions' => ['Service staff', 'Optional: Dessert bar'],
        'termsAndConditions' => ['Payment to CatApp', 'No outside food'],
    ])->and(array_intersect(quotationsDirectKeys($res->json()), ['partnerPayable', 'margin', 'commission', 'phone', 'contactPhone']))->toBe([]);

    $line = AcceptedLine::query()->sole();
    expect($line->source)->toBe('quotation')
        ->and($line->proposal_id)->toBeNull()
        ->and($line->decision_id)->toBeNull()
        ->and($line->pricing_decision_id)->toBe(PricingDecision::query()->where('quotation_id', $s['cheap']->id)->where('status', 'active')->value('id'))
        ->and($line->agreed_amount)->toBe(9_526_000)
        ->and($line->partner_payable)->toBe(8_518_000)
        ->and($line->commission)->toBe(1_008_000)
        ->and($line->advance_amount)->toBe(0)
        ->and($line->optional_ids)->toBe(['o1']);

    $b = Booking::query()->sole();
    expect($b->source)->toBe('quotation')
        ->and($b->decision_id)->toBeNull()
        ->and($b->status)->toBe(BookingStatus::PartnerConfirmationPending)
        ->and($b->margin)->toBe(1_008_000)
        ->and($b->revisions()->where('kind', 'created')->value('summary'))->toBe("Created from quotation {$s['cheap']->reference} v1 (accepted in the app)")
        ->and($s['dear']->refresh()->status)->toBe(QuotationStatus::Superseded)
        ->and($s['cheap']->refresh()->status)->toBe(QuotationStatus::Approved);

    expect(DB::table('audit_logs')->where('action', 'quotation.accepted_by_customer')->where('entity_id', $s['cheap']->id)->exists())->toBeTrue()
        ->and(DB::table('activity_entries')->where('title', "Quotation {$s['cheap']->reference} accepted")->where('internal', false)->exists())->toBeTrue()
        ->and(DB::table('outbox_events')->where('type', 'customer_accepted')->where('title', "Customer accepted a quotation — confirm booking {$b->reference}")->exists())->toBeTrue()
        ->and(DB::table('outbox_events')->where('dedupe_key', "confirm-request:{$b->id}")->count())->toBe(1)
        ->and(bookingsTask("confirm-booking:{$b->id}"))->not->toBeNull();

    // The list now shows only the accepted quotation; the other one is "not selected" in its detail.
    $rows = eventsApp($s['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->assertOk()->json('data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['id' => $s['cheap']->id, 'status' => 'accepted', 'canAccept' => false, 'price' => 9_408_000])
        ->and($rows[0]['statusMessage'])->toContain($b->reference);
    $s['dear']->forceFill(['customer_first_shown_at' => Carbon::now()])->save();
    eventsApp($s['token'], 'GET', "/quotations/{$s['dear']->id}")->assertOk()
        ->assertJsonPath('data.status', 'not_selected')->assertJsonPath('data.canAccept', false);

    // Emails: the winner is asked to confirm; the other partner is told, without the winner's name.
    $confirm = quotationsDirectMails("Please confirm booking {$b->reference}");
    $notSelected = quotationsDirectMails("Update on your quotation {$s['dear']->reference}");
    expect($confirm)->toHaveCount(1)
        ->and($confirm[0]->hasTo(sourcingPartnerUser($s['cheapPartner'])->email))->toBeTrue()
        ->and($notSelected)->toHaveCount(1)
        ->and($notSelected[0]->hasTo(sourcingPartnerUser($s['dearPartner'])->email))->toBeTrue()
        ->and($notSelected[0]->render())->not->toContain('Cheap Caterers');
});

it('replays an idempotent accept without a second booking', function () {
    $s = quotationsDirectScene();
    $key = (string) Str::uuid();

    $first = quotationsDirectAccept($s['token'], $s['cheap'], [], $key)->assertOk()->json('data.booking.id');
    $second = quotationsDirectAccept($s['token'], $s['cheap'], [], $key)->assertOk()->json('data.booking.id');

    expect($second)->toBe($first)
        ->and(Booking::query()->count())->toBe(1)
        ->and(quotationsDirectMails('Please confirm booking '.Booking::query()->sole()->reference))->toHaveCount(1);
    eventsApp($s['token'], 'POST', "/quotations/{$s['cheap']->id}/accept", ['version' => 1])->assertStatus(400);
});

it('refuses an accept that no longer holds', function (Closure $prepare, int $status, string $message) {
    $s = quotationsDirectScene();
    Quotation::query()->whereKey([$s['cheap']->id, $s['dear']->id])->update(['customer_first_shown_at' => Carbon::now()]);
    $body = $prepare($s) ?? [];

    $res = quotationsDirectAccept($s['token'], $s['cheap']->refresh(), $body)->assertStatus($status)->assertJsonPath('message', $message);
    if ($message === 'The partner updated this quotation. Please review it again.') {
        $res->assertJsonPath('errors.version.0', $message);
    }
    expect(AcceptedLine::query()->where('quotation_id', $s['cheap']->id)->count())->toBe(0);
})->with([
    'version changed' => [fn (array $s) => ['version' => 2], 409, 'The partner updated this quotation. Please review it again.'],
    'expired' => [function (array $s): void {
        $s['cheap']->forceFill(['status' => QuotationStatus::Expired])->save();
    }, 409, 'This quotation has expired.'],
    'hidden' => [function (array $s): void {
        $s['cheap']->forceFill(['customer_hidden_at' => Carbon::now()])->save();
    }, 409, 'This quotation is no longer available.'],
    'in revision' => [function (array $s): void {
        $s['cheap']->forceFill(['status' => QuotationStatus::Submitted])->save();
    }, 409, 'This quotation is no longer available.'],
    'service booked' => [function (array $s): void {
        quotationsDirectAccept($s['token'], $s['dear'])->assertOk();
    }, 409, 'This service already has a booking.'],
    'service cancelled' => [function (array $s): void {
        $s['sr']->forceFill(['cancelled_at' => Carbon::now()])->save();
    }, 409, 'The service was cancelled.'],
    'unknown extra' => [fn (array $s) => ['optionalIds' => ['nope']], 422, 'An optional extra does not belong to this quotation.'],
    'bad version' => [fn (array $s) => ['version' => 'one'], 422, 'Send the quotation version you reviewed.'],
]);

it('404s an accept of a quotation the customer never saw', function () {
    $s = quotationsDirectScene();
    $s['cheap']->forceFill(['customer_hidden_at' => Carbon::now()])->save();

    quotationsDirectAccept($s['token'], $s['cheap'])->assertNotFound();
});

it('keeps the existing 409 when a proposal includes a service accepted directly', function () {
    $s = quotationsDirectScene();
    $proposal = proposalsPublished($s['event'], [$s['dear']]);
    quotationsDirectAccept($s['token'], $s['cheap'])->assertOk();

    eventsApp($s['token'], 'POST', "/proposals/{$proposal->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409);
    expect(Booking::query()->count())->toBe(1);
});

it('does not offer a directly accepted quotation again after its booking is cancelled', function () {
    $s = quotationsDirectScene();
    $s['cheap']->forceFill(['customer_first_shown_at' => Carbon::now()])->save();
    quotationsDirectAccept($s['token'], $s['cheap'])->assertOk();
    $b = bookingsAt(Booking::query()->sole(), BookingStatus::Cancelled);
    ReleaseAcceptedLines::forBooking($b->id);

    expect(CustomerVisibility::reason($s['cheap']->refresh()))->toBe(CustomerVisibility::BOOKING_CANCELLED);
    eventsApp($s['token'], 'GET', "/quotations/{$s['cheap']->id}")->assertOk()->assertJsonPath('data.status', 'withdrawn');
});

// ------------------------------------------------------------------ staff

it('lets staff hide a quotation and show it again', function () {
    $s = quotationsDirectScene();
    $staff = quotationsWpStaffWith(['quotations.review', 'events.view.all'], 'Rita Reviewer');
    $url = "/quotations/{$s['cheap']->id}/customer-visibility";
    $version = fn (): array => ['If-Unmodified-Since-Version' => (string) $s['cheap']->refresh()->version];

    bookingsAdmin($staff, 'POST', $url, ['visible' => false, 'reason' => 'x'])->assertStatus(428);
    bookingsAdmin($staff, 'POST', $url, ['visible' => false], $version())->assertStatus(422)
        ->assertJsonPath('message', 'Say why the customer should not see this quotation.');
    bookingsAdmin($staff, 'POST', $url, ['visible' => 'no', 'reason' => 'x'], $version())->assertStatus(422);
    bookingsAdmin($staff, 'POST', $url, ['visible' => false, 'reason' => 'Menu needs a check'], ['If-Unmodified-Since-Version' => '999'])->assertStatus(409);

    bookingsAdmin($staff, 'POST', $url, ['visible' => false, 'reason' => 'Menu needs a check'], $version())->assertOk()
        ->assertJsonPath('data.customerVisibility.visible', false)
        ->assertJsonPath('data.customerVisibility.reason', 'hidden_by_staff')
        ->assertJsonPath('data.customerVisibility.hiddenByName', 'Rita Reviewer')
        ->assertJsonPath('data.customerVisibility.hiddenReason', 'Menu needs a check');
    expect(array_column(eventsApp($s['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->json('data'), 'id'))->toBe([$s['dear']->id])
        ->and(DB::table('audit_logs')->where('action', 'quotation.customer_hidden')->count())->toBe(1)
        ->and(DB::table('activity_entries')->where('title', "{$s['cheap']->reference} hidden from the customer")->value('internal'))->toBeTrue();

    $detail = bookingsAdmin($staff, 'GET', "/quotations/{$s['cheap']->id}")->assertOk();
    $detail->assertJsonPath('data.customerVisibility.reason', 'hidden_by_staff')->assertJsonPath('data.acceptedByCustomer', null);
    $rows = collect(bookingsAdmin($staff, 'GET', '/quotations')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$s['cheap']->id]['customerVisible'])->toBeFalse()->and($rows[$s['dear']->id]['customerVisible'])->toBeTrue();

    bookingsAdmin($staff, 'POST', $url, ['visible' => true], $version())->assertOk()->assertJsonPath('data.customerVisibility.visible', true);
    expect(DB::table('audit_logs')->where('action', 'quotation.customer_shown')->count())->toBe(1)
        ->and(eventsApp($s['token'], 'GET', "/service-requests/{$s['sr']->id}/quotations")->json('data'))->toHaveCount(2);

    // Shown before (the helper approval counts once it is visible): no partner email on show-again.
    expect(quotationsDirectMails("Your quotation {$s['cheap']->reference} is now with the customer"))->toHaveCount(1);
    bookingsAdmin($staff, 'POST', $url, ['visible' => false, 'reason' => 'Again'], $version())->assertOk();
    bookingsAdmin($staff, 'POST', $url, ['visible' => true], $version())->assertOk();
    expect(quotationsDirectMails("Your quotation {$s['cheap']->reference} is now with the customer"))->toHaveCount(1);
});

it('checks permissions and blocks hiding an accepted quotation', function () {
    $s = quotationsDirectScene();
    $url = "/quotations/{$s['cheap']->id}/customer-visibility";
    $nobody = quotationsWpStaffWith(['events.view.all']);
    $approver = quotationsWpStaffWith(['quotations.approve', 'events.view.all']);

    bookingsAdmin($nobody, 'POST', $url, ['visible' => false, 'reason' => 'x'], ['If-Unmodified-Since-Version' => (string) $s['cheap']->version])->assertForbidden();

    $booking = quotationsDirectAccept($s['token'], $s['cheap'])->assertOk()->json('data.booking');
    bookingsAdmin($approver, 'POST', $url, ['visible' => false, 'reason' => 'x'], ['If-Unmodified-Since-Version' => (string) $s['cheap']->refresh()->version])
        ->assertStatus(409)->assertJsonPath('message', 'The customer has already accepted this quotation.');
    bookingsAdmin($approver, 'GET', "/quotations/{$s['cheap']->id}")->assertOk()
        ->assertJsonPath('data.acceptedByCustomer.bookingId', $booking['id'])
        ->assertJsonPath('data.acceptedByCustomer.bookingReference', $booking['reference'])
        ->assertJsonPath('data.customerVisibility.reason', 'service_booked');
});

it('makes a quotation visible when staff approve it and emails the partner once', function () {
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering'], ['customer' => $app['customer']]);
    $partner = sourcingPartner();
    $q = quotationsSubmitted(sourcingInvitation(sourcingServiceRequest($event), $partner));
    $approver = quotationsWpStaffWith(['quotations.approve', 'quotations.review', 'events.view.all']);

    bookingsAdmin($approver, 'POST', "/quotations/{$q->id}/approve", ['version' => 1])->assertNoContent();

    expect($q->refresh()->customer_first_shown_at)->not->toBeNull()
        ->and(eventsApp($app['token'], 'GET', "/quotations/{$q->id}")->assertOk()->json('data.status'))->toBe('available');
    $mails = quotationsDirectMails("Your quotation {$q->reference} is now with the customer");
    expect($mails)->toHaveCount(1)->and($mails[0]->hasTo(sourcingPartnerUser($partner)->email))->toBeTrue();

    // A revision re-enters review (hidden); the new approval shows it again without a second email.
    quotationsAddVersion($q, quotationsContent(), QuotationVersionKind::PartnerRevision);
    $q->refresh()->forceFill(['status' => QuotationStatus::Submitted])->save();
    expect(eventsApp($app['token'], 'GET', "/service-requests/{$q->service_request_id}/quotations")->json('data'))->toBe([]);
    bookingsAdmin($approver, 'POST', "/quotations/{$q->id}/approve", ['version' => 2])->assertNoContent();
    expect(eventsApp($app['token'], 'GET', "/quotations/{$q->id}")->json('data.version'))->toBe(2)
        ->and(quotationsDirectMails("Your quotation {$q->reference} is now with the customer"))->toHaveCount(1);
});
