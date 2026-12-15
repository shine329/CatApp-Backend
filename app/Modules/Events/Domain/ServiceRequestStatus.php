<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/** Internal service request status (console `ServiceRequestStatus`, M1 spec § 6.2). Derived. */
enum ServiceRequestStatus: string
{
    case PendingReview = 'pendingReview';
    case ClarificationRequired = 'clarificationRequired';
    case CollectingQuotations = 'collectingQuotations';
    case QuotationsUnderReview = 'quotationsUnderReview';
    case ReadyForProposal = 'readyForProposal';
    case ProposalPublished = 'proposalPublished';
    case AcceptedPendingConfirmation = 'acceptedPendingConfirmation';
    case Booked = 'booked';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** Customer-facing code sent on `/app` (spec § 6.3). `partner_unavailable` is never sent in M1. */
    public function customerCode(): string
    {
        return match ($this) {
            self::PendingReview => 'pending_review',
            self::ClarificationRequired => 'clarification_required',
            self::CollectingQuotations, self::QuotationsUnderReview, self::ReadyForProposal => 'awaiting_quotations',
            self::ProposalPublished => 'quotations_available',
            self::AcceptedPendingConfirmation => 'accepted_pending_confirmation',
            self::Booked => 'booked',
            self::Completed => 'completed',
            self::Cancelled => 'cancelled',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
