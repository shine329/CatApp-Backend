<?php

declare(strict_types=1);

use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\EventGraph;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\MoneyFormat;
use App\Modules\Events\Domain\NextAction;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Domain\StatusDerivation;

/*
 * Golden tests for the port of the console `event-status.ts` (spec § 6.2),
 * the customer mapping (§ 6.3), `next-action.ts` and `formatMoneyCompact`.
 */

const EVENTS_TODAY = '2027-03-10';

/** @param array<string, mixed> $event */
function eventsGraph(array $event = [], array $srs = [['id' => 'sr1']], array $extra = []): EventGraph
{
    return new EventGraph(
        [
            'isDraft' => false, 'cancelled' => false, 'closed' => false, 'assignedExecutiveId' => 'exec',
            'clarificationOpen' => false, 'verified' => true, 'date' => '2027-06-01', ...$event,
        ],
        array_map(fn (array $s): array => ['cancelled' => false, 'clarificationOpen' => false, ...$s], $srs),
        $extra['invitations'] ?? [],
        $extra['quotations'] ?? [],
        $extra['proposals'] ?? [],
        $extra['bookings'] ?? [],
    );
}

function eventsDerive(EventGraph $g): EventStatus
{
    return StatusDerivation::event($g, EVENTS_TODAY);
}

it('derives the lifecycle states before quotations', function () {
    expect(eventsDerive(eventsGraph(['isDraft' => true, 'cancelled' => true])))->toBe(EventStatus::Draft)
        ->and(eventsDerive(eventsGraph(['cancelled' => true, 'closed' => true])))->toBe(EventStatus::Cancelled)
        ->and(eventsDerive(eventsGraph(['closed' => true])))->toBe(EventStatus::Completed)
        ->and(eventsDerive(eventsGraph(['assignedExecutiveId' => null])))->toBe(EventStatus::Unassigned)
        ->and(eventsDerive(eventsGraph([], [])))->toBe(EventStatus::UnderReview)
        ->and(eventsDerive(eventsGraph([], [['id' => 'sr1', 'cancelled' => true]])))->toBe(EventStatus::UnderReview)
        ->and(eventsDerive(eventsGraph(['verified' => false])))->toBe(EventStatus::UnderReview)
        ->and(eventsDerive(eventsGraph(['clarificationOpen' => true])))->toBe(EventStatus::ClarificationRequired)
        ->and(eventsDerive(eventsGraph([], [['id' => 'sr1', 'clarificationOpen' => true]])))->toBe(EventStatus::ClarificationRequired)
        ->and(eventsDerive(eventsGraph()))->toBe(EventStatus::UnderReview);
});

it('derives quotation, proposal and booking states', function () {
    $inv = ['invitations' => [['serviceRequestId' => 'sr1', 'status' => 'sent', 'deadline' => null]]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $inv)))->toBe(EventStatus::CollectingQuotations);

    $withdrawn = ['invitations' => [['serviceRequestId' => 'sr1', 'status' => 'withdrawn_by_admin', 'deadline' => null]]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $withdrawn)))->toBe(EventStatus::UnderReview);

    $quote = ['quotations' => [['serviceRequestId' => 'sr1', 'status' => 'submitted', 'hasVersions' => true]]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $quote)))->toBe(EventStatus::QuotationsUnderReview);

    $proposal = fn (string $status) => ['proposals' => [['status' => $status, 'reference' => 'PRP-1', 'publishedServiceRequestIds' => ['sr1']]]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $proposal('published'))))->toBe(EventStatus::ProposalPublished)
        ->and(eventsDerive(eventsGraph([], [['id' => 'sr1']], $proposal('viewed'))))->toBe(EventStatus::AwaitingCustomerDecision);

    $pending = ['bookings' => [['serviceRequestId' => 'sr1', 'status' => 'confirmation_pending']]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $pending)))->toBe(EventStatus::BookingConfirmationPending);

    $partial = ['bookings' => [['serviceRequestId' => 'sr1', 'status' => 'confirmed']]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1'], ['id' => 'sr2']], $partial)))->toBe(EventStatus::PartiallyBooked);
});

it('derives the booked states from the event date', function () {
    $booked = ['bookings' => [['serviceRequestId' => 'sr1', 'status' => 'confirmed']]];
    expect(eventsDerive(eventsGraph(['date' => '2027-06-01'], [['id' => 'sr1']], $booked)))->toBe(EventStatus::FullyBooked)
        ->and(eventsDerive(eventsGraph(['date' => '2027-03-17'], [['id' => 'sr1']], $booked)))->toBe(EventStatus::EventPreparation)
        ->and(eventsDerive(eventsGraph(['date' => '2027-03-18'], [['id' => 'sr1']], $booked)))->toBe(EventStatus::FullyBooked)
        ->and(eventsDerive(eventsGraph(['date' => EVENTS_TODAY], [['id' => 'sr1']], $booked)))->toBe(EventStatus::InProgress)
        ->and(eventsDerive(eventsGraph(['date' => '2027-03-01'], [['id' => 'sr1']], $booked)))->toBe(EventStatus::InProgress)
        ->and(eventsDerive(eventsGraph(['date' => null], [['id' => 'sr1']], $booked)))->toBe(EventStatus::FullyBooked);

    $done = ['bookings' => [['serviceRequestId' => 'sr1', 'status' => 'completed']]];
    expect(eventsDerive(eventsGraph([], [['id' => 'sr1']], $done)))->toBe(EventStatus::Completed);
});

it('derives service request statuses', function () {
    $g = eventsGraph([], [['id' => 'sr1']], [
        'quotations' => [['serviceRequestId' => 'sr1', 'status' => 'approved', 'hasVersions' => true]],
    ]);
    expect(StatusDerivation::serviceRequest($g, ['id' => 'sr1', 'cancelled' => false, 'clarificationOpen' => false]))->toBe(ServiceRequestStatus::ReadyForProposal)
        ->and(StatusDerivation::serviceRequest($g, ['id' => 'sr1', 'cancelled' => true, 'clarificationOpen' => false]))->toBe(ServiceRequestStatus::Cancelled)
        ->and(StatusDerivation::serviceRequest($g, ['id' => 'sr2', 'cancelled' => false, 'clarificationOpen' => true]))->toBe(ServiceRequestStatus::ClarificationRequired)
        ->and(StatusDerivation::serviceRequest($g, ['id' => 'sr2', 'cancelled' => false, 'clarificationOpen' => false]))->toBe(ServiceRequestStatus::PendingReview);
});

it('maps internal statuses to the customer-facing codes', function () {
    $map = [];
    foreach (EventStatus::cases() as $s) {
        $map[$s->value] = $s->customerCode();
    }
    expect($map)->toBe([
        'draft' => 'draft', 'submitted' => 'submitted', 'unassigned' => 'submitted', 'underReview' => 'under_review',
        'clarificationRequired' => 'clarification_required', 'collectingQuotations' => 'collecting_quotations',
        'quotationsUnderReview' => 'collecting_quotations', 'proposalPublished' => 'quotations_available',
        'awaitingCustomerDecision' => 'awaiting_customer_decision', 'bookingConfirmationPending' => 'booking_confirmation_pending',
        'partiallyBooked' => 'partially_booked', 'fullyBooked' => 'fully_booked', 'eventPreparation' => 'fully_booked',
        'inProgress' => 'in_progress', 'completed' => 'completed', 'cancelled' => 'cancelled',
    ]);
    expect(ServiceRequestStatus::ReadyForProposal->customerCode())->toBe('awaiting_quotations')
        ->and(ServiceRequestStatus::AcceptedPendingConfirmation->customerCode())->toBe('accepted_pending_confirmation')
        ->and(ServiceRequestStatus::PendingReview->customerCode())->toBe('pending_review');
});

it('computes the next action and attention flag', function () {
    expect(NextAction::for(eventsGraph(['assignedExecutiveId' => null]), EventStatus::Unassigned, EVENTS_TODAY)['key'] ?? null)->toBe('assign')
        ->and(NextAction::for(eventsGraph(['isDraft' => true]), EventStatus::Draft, EVENTS_TODAY)['key'] ?? null)->toBe('submit')
        ->and(NextAction::for(eventsGraph(['verified' => false]), EventStatus::UnderReview, EVENTS_TODAY)['key'] ?? null)->toBe('verify')
        ->and(NextAction::for(eventsGraph(['cancelled' => true]), EventStatus::Cancelled, EVENTS_TODAY))->toBeNull()
        ->and(NextAction::needsAttention(0, Priority::Normal, EventStatus::Unassigned))->toBeTrue()
        ->and(NextAction::needsAttention(1, Priority::Normal, EventStatus::UnderReview))->toBeTrue()
        ->and(NextAction::needsAttention(0, Priority::Urgent, EventStatus::UnderReview))->toBeTrue()
        ->and(NextAction::needsAttention(0, Priority::Normal, EventStatus::UnderReview))->toBeFalse();
});

it('formats money and budget labels like the console', function () {
    expect(MoneyFormat::compact(45_000_00))->toBe('₹45K')
        ->and(MoneyFormat::compact(1_20_000_00))->toBe('₹1.2L')
        ->and(MoneyFormat::compact(3_40_00_000_00))->toBe('₹3.4Cr')
        ->and(MoneyFormat::compact(999_00))->toBe('₹999')
        ->and(MoneyFormat::budgetLabel(BudgetMode::Range, 5_00_000_00, 8_00_000_00, null))->toBe('Not decided')
        ->and(MoneyFormat::budgetLabel(BudgetMode::Range, null, 5_00_000_00, 8_00_000_00))->toBe('₹5L–₹8L')
        ->and(MoneyFormat::budgetLabel(BudgetMode::Amount, 0, null, null))->toBe('Not decided')
        ->and(MoneyFormat::budgetLabel(BudgetMode::Undecided, 100, null, null))->toBe('Not decided');
});
