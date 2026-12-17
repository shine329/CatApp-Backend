<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Domain;

use App\Shared\StateMachine\TransitionalEnum;

/** Console `ProposalStatus` with `PROPOSAL_TRANSITIONS` (M2 spec § 2.3). */
enum ProposalStatus: string implements TransitionalEnum
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Published = 'published';
    case Viewed = 'viewed';
    case ClarificationRequested = 'clarification_requested';
    case ModificationRequested = 'modification_requested';
    case PartiallyAccepted = 'partially_accepted';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Superseded = 'superseded';
    case Withdrawn = 'withdrawn';

    /** Message entity for `StateMachine::assert`. */
    public const ENTITY = 'proposal';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval, self::Approved, self::Withdrawn],
            self::PendingApproval => [self::Approved, self::Draft, self::Withdrawn],
            self::Approved => [self::Published, self::Draft, self::Withdrawn],
            self::Published => [self::Viewed, self::ClarificationRequested, self::ModificationRequested, self::Accepted, self::PartiallyAccepted, self::Declined, self::Expired, self::Superseded, self::Withdrawn],
            self::Viewed => [self::ClarificationRequested, self::ModificationRequested, self::Accepted, self::PartiallyAccepted, self::Declined, self::Expired, self::Superseded, self::Withdrawn],
            self::ClarificationRequested => [self::Viewed, self::Accepted, self::PartiallyAccepted, self::Declined, self::Superseded, self::Expired, self::Withdrawn],
            self::ModificationRequested => [self::Superseded, self::Declined, self::Expired, self::Withdrawn, self::Accepted, self::PartiallyAccepted],
            self::PartiallyAccepted => [self::Accepted, self::Superseded],
            self::Declined, self::Expired => [self::Superseded],
            self::Accepted, self::Superseded, self::Withdrawn => [],
        };
    }

    /**
     * Console `LIVE_PROPOSAL_STATUSES`: published and waiting for the customer.
     *
     * @return list<string>
     */
    public static function liveValues(): array
    {
        return [self::Published->value, self::Viewed->value, self::ClarificationRequested->value, self::ModificationRequested->value];
    }

    public function isLive(): bool
    {
        return in_array($this->value, self::liveValues(), true);
    }

    /**
     * Being prepared or revised (a published version may still exist).
     *
     * @return list<string>
     */
    public static function workingValues(): array
    {
        return [self::Draft->value, self::PendingApproval->value, self::Approved->value];
    }
}
