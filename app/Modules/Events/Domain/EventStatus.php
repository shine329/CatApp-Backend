<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/**
 * Internal event status (console `EventStatus`, M1 spec § 6.2). Derived, never
 * set directly; `/admin` sends these camelCase codes (decision 2) and `/app`
 * sends the customer code (spec § 6.3).
 */
enum EventStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Unassigned = 'unassigned';
    case UnderReview = 'underReview';
    case ClarificationRequired = 'clarificationRequired';
    case CollectingQuotations = 'collectingQuotations';
    case QuotationsUnderReview = 'quotationsUnderReview';
    case ProposalPublished = 'proposalPublished';
    case AwaitingCustomerDecision = 'awaitingCustomerDecision';
    case BookingConfirmationPending = 'bookingConfirmationPending';
    case PartiallyBooked = 'partiallyBooked';
    case FullyBooked = 'fullyBooked';
    case EventPreparation = 'eventPreparation';
    case InProgress = 'inProgress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** `REQUEST_PIPELINE_STATUSES` (console event-status.ts). */
    public const PIPELINE = [
        'submitted', 'unassigned', 'underReview', 'clarificationRequired', 'collectingQuotations',
        'quotationsUnderReview', 'proposalPublished', 'awaitingCustomerDecision', 'bookingConfirmationPending', 'partiallyBooked',
    ];

    /** Customer-facing code sent on `/app` (spec § 6.3). */
    public function customerCode(): string
    {
        return match ($this) {
            self::Draft => 'draft',
            self::Submitted, self::Unassigned => 'submitted',
            self::UnderReview => 'under_review',
            self::ClarificationRequired => 'clarification_required',
            self::CollectingQuotations, self::QuotationsUnderReview => 'collecting_quotations',
            self::ProposalPublished => 'quotations_available',
            self::AwaitingCustomerDecision => 'awaiting_customer_decision',
            self::BookingConfirmationPending => 'booking_confirmation_pending',
            self::PartiallyBooked => 'partially_booked',
            self::FullyBooked, self::EventPreparation => 'fully_booked',
            self::InProgress => 'in_progress',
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
