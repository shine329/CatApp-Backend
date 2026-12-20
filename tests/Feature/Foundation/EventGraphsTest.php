<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\BackfillBookings;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\NextAction;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventGraphs;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Support\Carbon;

/*
 * WP0: `EventGraphs::of` feeds the M2 rows into the unchanged derivation
 * (M2 spec § 7.5). Golden statuses for each new branch, from seeded rows.
 */

function foundationStatuses(Event $event): array
{
    $event = sourcingRefresh($event);

    return [
        'event' => $event->status_internal,
        'app' => $event->status_customer,
        'srs' => $event->serviceRequests->map(fn ($s) => $s->status_internal)->all(),
        'srApp' => $event->serviceRequests->map(fn ($s) => $s->status_customer)->all(),
    ];
}

it('walks the event from verified to booking confirmation pending', function () {
    $event = sourcingVerifiedEvent(['catering', 'photography']);
    $catering = sourcingServiceRequest($event, 'catering');
    $photo = sourcingServiceRequest($event, 'photography');

    expect(foundationStatuses($event))->toMatchArray(['event' => EventStatus::UnderReview, 'srs' => [ServiceRequestStatus::PendingReview, ServiceRequestStatus::PendingReview]]);

    // Invitations → collecting quotations (app collecting_quotations).
    $pc = sourcingPartner('catering');
    $pp = sourcingPartner('photography');
    $ic = sourcingInvitation($catering, $pc);
    $ip = sourcingInvitation($photo, $pp);
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::CollectingQuotations)
        ->and($s['app'])->toBe('collecting_quotations')
        ->and($s['srs'])->toBe([ServiceRequestStatus::CollectingQuotations, ServiceRequestStatus::CollectingQuotations]);

    // A submitted quotation → quotations under review.
    $qc = quotationsSubmitted($ic);
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::QuotationsUnderReview)
        ->and($s['app'])->toBe('collecting_quotations')
        ->and($s['srs'])->toBe([ServiceRequestStatus::QuotationsUnderReview, ServiceRequestStatus::CollectingQuotations]);

    // Approved → SR ready for proposal; the event stays in review.
    $qc = quotationsApproved($qc);
    $qp = quotationsApproved($ip);
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::QuotationsUnderReview)
        ->and($s['srs'])->toBe([ServiceRequestStatus::ReadyForProposal, ServiceRequestStatus::ReadyForProposal]);

    // Published → proposal published / app quotations_available.
    $proposal = proposalsPublished($event, [$qc, $qp]);
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::ProposalPublished)
        ->and($s['app'])->toBe('quotations_available')
        ->and($s['srs'])->toBe([ServiceRequestStatus::ProposalPublished, ServiceRequestStatus::ProposalPublished]);

    // Viewed → awaiting customer decision.
    $proposal->forceFill(['status' => ProposalStatus::Viewed])->save();
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::AwaitingCustomerDecision)
        ->and($s['app'])->toBe('awaiting_customer_decision');

    // Partial acceptance (catering only): the M3 booking → booking confirmation pending.
    proposalsAccepted($proposal, ['line-1'], ['line-1:o1']);
    app(BackfillBookings::class)->run();
    $s = foundationStatuses($event);
    expect($s['event'])->toBe(EventStatus::BookingConfirmationPending)
        ->and($s['app'])->toBe('booking_confirmation_pending')
        ->and($s['srs'])->toBe([ServiceRequestStatus::AcceptedPendingConfirmation, ServiceRequestStatus::ProposalPublished])
        ->and($s['srApp'][0])->toBe('accepted_pending_confirmation');

    // Cancelling the booking (and releasing its line) leaves the service open again.
    bookingsAt(Booking::query()->sole(), BookingStatus::Cancelled);
    AcceptedLine::query()->sole()->forceFill(['released_at' => Carbon::now(), 'released_reason' => 'booking_cancelled'])->save();
    $s = foundationStatuses($event);
    expect($s['srs'][0])->toBe(ServiceRequestStatus::ProposalPublished)
        // Console event-status.ts: a partially_accepted proposal is not LIVE at event level.
        ->and($s['event'])->toBe(EventStatus::UnderReview);

    // The proposal keeps its partial acceptance.
    $proposal->refresh();
    expect($proposal->status)->toBe(ProposalStatus::PartiallyAccepted);
});

it('fills the graph facts in the shapes the derivation expects', function () {
    ['event' => $event, 'proposal' => $proposal, 'invitations' => $invs] = sourcingScenario(['catering']);
    $sr = sourcingServiceRequest($event, 'catering');
    proposalsAccepted($proposal);
    app(BackfillBookings::class)->run();

    $g = EventGraphs::of($event->refresh(), $event->serviceRequests);
    expect($g->invitations)->toBe([['serviceRequestId' => $sr->id, 'status' => 'quoted', 'deadline' => $invs['catering']->deadline?->toIso8601ZuluString()]])
        ->and($g->quotations)->toBe([['serviceRequestId' => $sr->id, 'status' => 'approved', 'hasVersions' => true]])
        ->and($g->proposals)->toBe([['status' => 'accepted', 'reference' => $proposal->reference, 'publishedServiceRequestIds' => [$sr->id]]])
        ->and($g->bookings)->toBe([['serviceRequestId' => $sr->id, 'status' => 'confirmation_pending']]);

    // Every booking status is a fact, cancelled ones included.
    bookingsAt(Booking::query()->sole(), BookingStatus::Cancelled);
    expect(EventGraphs::of($event->refresh(), $event->serviceRequests)->bookings)->toBe([['serviceRequestId' => $sr->id, 'status' => 'cancelled']]);
});

it('batch-loads the M2 facts of several events', function () {
    $a = sourcingScenario(['catering'], publish: false)['event'];
    $b = sourcingVerifiedEvent(['photography']);
    $facts = EventGraphs::sourcingFacts([$a->id, $b->id]);

    expect(array_keys($facts))->toBe([$a->id, $b->id])
        ->and($facts[$a->id]['invitations'])->toHaveCount(1)
        ->and($facts[$a->id]['quotations'])->toHaveCount(1)
        ->and($facts[$a->id]['proposals'])->toBe([])
        ->and($facts[$b->id])->toBe(['invitations' => [], 'quotations' => [], 'proposals' => [], 'bookings' => []])
        ->and(EventGraphs::sourcingFacts([]))->toBe([]);

    // Passing preloaded facts gives the same graph as loading them.
    expect(EventGraphs::of($a, null, $facts[$a->id]))->toEqual(EventGraphs::of($a));
});

it('keeps drafts and unpublished proposals out of the derivation', function () {
    ['event' => $event, 'quotations' => $qs] = sourcingScenario(['catering'], publish: false);
    $p = proposalsPublished($event, array_values($qs), ['status' => ProposalStatus::Draft]);
    // A proposal under revision still has its published version, but is not live.
    expect(foundationStatuses($event)['event'])->toBe(EventStatus::QuotationsUnderReview);

    $p->forceFill(['status' => ProposalStatus::Withdrawn])->save();
    expect(foundationStatuses($event)['event'])->toBe(EventStatus::QuotationsUnderReview);
});

it('derives withdrawn-only invitations and overdue next actions', function () {
    $event = sourcingVerifiedEvent(['catering']);
    $sr = sourcingServiceRequest($event, 'catering');
    $inv = sourcingInvitation($sr, sourcingPartner('catering'), ['deadline' => Carbon::now()->subDays(2)]);

    $fresh = sourcingRefresh($event);
    $next = NextAction::for(EventGraphs::of($fresh), $fresh->status_internal, BusinessDate::today());
    expect($fresh->status_internal)->toBe(EventStatus::CollectingQuotations)
        ->and($next['key'] ?? null)->toBe('chase-partners');

    $inv->forceFill(['status' => InvitationStatus::WithdrawnByAdmin])->save();
    expect(foundationStatuses($event)['event'])->toBe(EventStatus::UnderReview);
});
