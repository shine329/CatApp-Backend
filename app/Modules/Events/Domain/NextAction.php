<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/**
 * Port of the console `core/domain/next-action.ts`: the single most relevant
 * next step for an event, in order of operational urgency (spec § 6.2).
 *
 * @phpstan-type Action array{key: string, label: string, detail: string, tab: string, tone: string}
 */
final class NextAction
{
    /** @return Action|null */
    public static function for(EventGraph $g, EventStatus $status, string $today, int $paymentsOverdue = 0, int $paymentsAwaitingVerification = 0): ?array
    {
        switch ($status) {
            case EventStatus::Draft:
                return self::make('submit', 'Complete and submit the request', 'The event is still a draft.', 'requirements', 'neutral');
            case EventStatus::Cancelled:
            case EventStatus::Completed:
                return null;
            case EventStatus::Unassigned:
                return self::make('assign', 'Assign a customer care executive', 'Nobody owns this event yet.', 'overview', 'danger');
            default:
                break;
        }

        if ($paymentsAwaitingVerification > 0) {
            return self::make('verify-payment', 'Verify payment proof', "{$paymentsAwaitingVerification} payment proof(s) waiting for accounts.", 'payments', 'warning');
        }
        if ($status === EventStatus::ClarificationRequired) {
            return self::make('clarify', 'Clarify requirements with the customer', 'A clarification is open.', 'communication', 'warning');
        }
        if (! $g->event['verified']) {
            return self::make('verify', 'Verify customer requirements', 'Confirm details with the customer before requesting quotations.', 'requirements', 'primary');
        }

        $active = $g->activeServiceRequests();
        $srStatus = [];
        foreach ($active as $s) {
            $srStatus[$s['id']] = StatusDerivation::serviceRequest($g, $s);
        }
        $count = fn (ServiceRequestStatus $st): int => count(array_filter($srStatus, fn (ServiceRequestStatus $x): bool => $x === $st));

        if (($n = $count(ServiceRequestStatus::AcceptedPendingConfirmation)) > 0) {
            return self::make('confirm-booking', 'Confirm accepted bookings', "{$n} accepted service(s) need partner reconfirmation and booking confirmation.", 'bookings', 'primary');
        }
        if ($paymentsOverdue > 0) {
            return self::make('chase-payment', 'Follow up overdue payment', "{$paymentsOverdue} instalment(s) overdue.", 'payments', 'danger');
        }
        foreach ($g->proposals as $p) {
            if ($p['status'] === 'modification_requested' || $p['status'] === 'clarification_requested') {
                return self::make('answer-customer', 'Respond to the customer’s proposal request', $p['reference'].': '.str_replace('_', ' ', $p['status']).'.', 'proposals', 'warning');
            }
        }
        $review = count(array_filter($g->quotations, fn (array $q): bool => $q['status'] === 'submitted' || $q['status'] === 'under_review'));
        if ($review > 0) {
            return self::make('review-quotes', 'Review submitted quotations', "{$review} quotation(s) waiting for internal review.", 'quotations', 'primary');
        }
        if (($n = $count(ServiceRequestStatus::PendingReview)) > 0) {
            return self::make('request-quotes', 'Request quotations from partners', "{$n} service(s) have no partner invitations yet.", 'services', 'primary');
        }
        $ready = $count(ServiceRequestStatus::ReadyForProposal);
        $openProposal = null;
        foreach ($g->proposals as $p) {
            if (in_array($p['status'], ['draft', 'pending_approval', 'approved'], true)) {
                $openProposal ??= $p;
            }
        }
        if ($ready > 0 && $openProposal === null) {
            return self::make('create-proposal', 'Create a proposal', "{$ready} service(s) have approved quotations.", 'proposals', 'primary');
        }
        if ($openProposal !== null) {
            $label = match ($openProposal['status']) {
                'approved' => 'Publish the approved proposal',
                'pending_approval' => 'Proposal awaiting approval',
                default => 'Finish the draft proposal',
            };

            return self::make('publish', $label, $openProposal['reference'], 'proposals', 'primary');
        }
        if ($status === EventStatus::ProposalPublished || $status === EventStatus::AwaitingCustomerDecision) {
            return self::make('follow-up-customer', 'Contact the customer for a decision', 'The proposal is with the customer.', 'communication', 'neutral');
        }
        $collecting = array_keys(array_filter($srStatus, fn (ServiceRequestStatus $x): bool => $x === ServiceRequestStatus::CollectingQuotations));
        if ($collecting !== []) {
            $overdue = count(array_filter(
                $g->invitations,
                fn (array $i): bool => in_array($i['serviceRequestId'], $collecting, true)
                    && in_array($i['status'], ['sent', 'viewed', 'accepted'], true)
                    && $i['deadline'] !== null && substr($i['deadline'], 0, 10) < $today,
            ));

            return $overdue > 0
                ? self::make('chase-partners', 'Follow up with partners', "{$overdue} quotation request(s) past deadline.", 'services', 'warning')
                : self::make('await-quotes', 'Waiting for partner quotations', count($collecting).' service(s) collecting quotations.', 'services', 'neutral');
        }
        if ($status === EventStatus::EventPreparation || $status === EventStatus::FullyBooked) {
            return self::make('reconfirm', 'Reconfirm arrangements before the event', 'All services are booked.', 'bookings', 'neutral');
        }
        if ($status === EventStatus::InProgress) {
            return self::make('complete', 'Mark services completed', 'Event date reached.', 'bookings', 'primary');
        }

        return null;
    }

    /** Console `needsAttention` (core/domain/attention.ts). */
    public static function needsAttention(int $overdueTasks, Priority $priority, EventStatus $status): bool
    {
        return $overdueTasks > 0
            || $priority === Priority::Urgent
            || $status === EventStatus::ClarificationRequired
            || $status === EventStatus::Unassigned;
    }

    /** @return Action */
    private static function make(string $key, string $label, string $detail, string $tab, string $tone): array
    {
        return ['key' => $key, 'label' => $label, 'detail' => $detail, 'tab' => $tab, 'tone' => $tone];
    }
}
