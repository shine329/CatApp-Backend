<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/**
 * Port of the console `core/domain/event-status.ts` (M1 spec § 6.2): first
 * match wins, in the console's order.
 *
 * @phpstan-import-type ServiceRequestFacts from EventGraph
 */
final class StatusDerivation
{
    /** Booking statuses that count as a firm commitment (console `BOOKED_STATUSES`). */
    public const BOOKED_STATUSES = ['confirmed', 'preparation', 'in_progress', 'completed', 'reschedule_requested', 'disputed'];

    /** Console `LIVE_PROPOSAL_STATUSES`. */
    public const LIVE_PROPOSAL_STATUSES = ['published', 'viewed', 'clarification_requested', 'modification_requested'];

    /** @param ServiceRequestFacts $sr */
    public static function serviceRequest(EventGraph $g, array $sr): ServiceRequestStatus
    {
        if ($sr['cancelled']) {
            return ServiceRequestStatus::Cancelled;
        }

        $bookings = array_values(array_filter(
            $g->bookings,
            fn (array $b): bool => $b['serviceRequestId'] === $sr['id'] && $b['status'] !== 'cancelled',
        ));
        $statuses = array_column($bookings, 'status');
        if (in_array('completed', $statuses, true) && array_unique($statuses) === ['completed']) {
            return ServiceRequestStatus::Completed;
        }
        if (array_intersect($statuses, self::BOOKED_STATUSES) !== []) {
            return ServiceRequestStatus::Booked;
        }
        if ($bookings !== []) {
            return ServiceRequestStatus::AcceptedPendingConfirmation;
        }
        if ($sr['clarificationOpen']) {
            return ServiceRequestStatus::ClarificationRequired;
        }

        foreach ($g->proposals as $p) {
            if (in_array($sr['id'], $p['publishedServiceRequestIds'], true)
                && (in_array($p['status'], self::LIVE_PROPOSAL_STATUSES, true) || $p['status'] === 'partially_accepted')) {
                return ServiceRequestStatus::ProposalPublished;
            }
        }

        $quotes = array_column(array_filter($g->quotations, fn (array $q): bool => $q['serviceRequestId'] === $sr['id']), 'status');
        if (in_array('approved', $quotes, true)) {
            return ServiceRequestStatus::ReadyForProposal;
        }
        if (in_array('submitted', $quotes, true) || in_array('under_review', $quotes, true)) {
            return ServiceRequestStatus::QuotationsUnderReview;
        }

        foreach ($g->invitations as $i) {
            if ($i['serviceRequestId'] === $sr['id'] && $i['status'] !== 'withdrawn_by_admin') {
                return ServiceRequestStatus::CollectingQuotations;
            }
        }

        return ServiceRequestStatus::PendingReview;
    }

    public static function event(EventGraph $g, string $today): EventStatus
    {
        $e = $g->event;
        if ($e['isDraft']) {
            return EventStatus::Draft;
        }
        if ($e['cancelled']) {
            return EventStatus::Cancelled;
        }
        if ($e['closed']) {
            return EventStatus::Completed;
        }
        // `submitted` is never derived: a submitted event with no owner is `unassigned`.
        if ($e['assignedExecutiveId'] === null) {
            return EventStatus::Unassigned;
        }

        $active = $g->activeServiceRequests();
        if ($active === []) {
            return EventStatus::UnderReview;
        }
        $statuses = array_map(fn (array $s): ServiceRequestStatus => self::serviceRequest($g, $s), $active);
        $all = fn (callable $p): bool => array_filter($statuses, fn ($s) => ! $p($s)) === [];
        $any = fn (callable $p): bool => array_filter($statuses, $p) !== [];
        $bookedLike = fn (ServiceRequestStatus $s): bool => $s === ServiceRequestStatus::Booked || $s === ServiceRequestStatus::Completed;

        if ($all(fn ($s) => $s === ServiceRequestStatus::Completed)) {
            return EventStatus::Completed;
        }
        if ($all($bookedLike)) {
            $date = $e['date'];
            // Past and not yet closed stays `inProgress` so it remains in the active queue.
            if ($date !== null && $date <= $today) {
                return EventStatus::InProgress;
            }
            if ($date !== null && BusinessDate::daysBetween($today, $date) <= 7) {
                return EventStatus::EventPreparation;
            }

            return EventStatus::FullyBooked;
        }
        if ($e['clarificationOpen'] || $any(fn ($s) => $s === ServiceRequestStatus::ClarificationRequired)) {
            return EventStatus::ClarificationRequired;
        }
        if (! $e['verified']) {
            return EventStatus::UnderReview;
        }
        if ($any(fn ($s) => $s === ServiceRequestStatus::AcceptedPendingConfirmation)) {
            return EventStatus::BookingConfirmationPending;
        }
        $live = array_filter($g->proposals, fn (array $p): bool => in_array($p['status'], self::LIVE_PROPOSAL_STATUSES, true));
        foreach ($live as $p) {
            if ($p['status'] !== 'published') {
                return EventStatus::AwaitingCustomerDecision;
            }
        }
        if ($live !== []) {
            return EventStatus::ProposalPublished;
        }
        if ($any($bookedLike)) {
            return EventStatus::PartiallyBooked;
        }
        if ($any(fn ($s) => $s === ServiceRequestStatus::QuotationsUnderReview || $s === ServiceRequestStatus::ReadyForProposal)) {
            return EventStatus::QuotationsUnderReview;
        }
        if ($any(fn ($s) => $s === ServiceRequestStatus::CollectingQuotations)) {
            return EventStatus::CollectingQuotations;
        }

        return EventStatus::UnderReview;
    }
}
