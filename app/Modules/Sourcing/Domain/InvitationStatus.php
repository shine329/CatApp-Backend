<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Domain;

use App\Shared\StateMachine\TransitionalEnum;

/** Console `InvitationStatus` with `INVITATION_TRANSITIONS` (M2 spec § 2.1). */
enum InvitationStatus: string implements TransitionalEnum
{
    case Sent = 'sent';
    case Viewed = 'viewed';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case ClarificationRequested = 'clarification_requested';
    case Quoted = 'quoted';
    case WithdrawnByAdmin = 'withdrawn_by_admin';
    case Expired = 'expired';

    /** Message entity for `StateMachine::assert`. */
    public const ENTITY = 'quotation request';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Sent => [self::Viewed, self::Accepted, self::Declined, self::ClarificationRequested, self::Quoted, self::WithdrawnByAdmin, self::Expired],
            self::Viewed => [self::Accepted, self::Declined, self::ClarificationRequested, self::Quoted, self::WithdrawnByAdmin, self::Expired],
            self::ClarificationRequested => [self::Accepted, self::Declined, self::Viewed, self::Quoted, self::WithdrawnByAdmin, self::Expired],
            self::Accepted => [self::Quoted, self::Declined, self::WithdrawnByAdmin, self::Expired],
            self::Quoted => [self::WithdrawnByAdmin],
            self::Declined, self::WithdrawnByAdmin => [],
            self::Expired => [self::Sent],
        };
    }

    /**
     * Invitations still waiting for the partner (withdrawn on event/SR cancel,
     * counted as overdue past the deadline).
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Sent->value, self::Viewed->value, self::Accepted->value, self::ClarificationRequested->value];
    }

    /** @return list<string> statuses the expiry job moves to `expired` (deadline + grace passed) */
    public static function expirableValues(): array
    {
        return [self::Sent->value, self::Viewed->value, self::Accepted->value];
    }

    /** @return list<string> statuses that free the (service request, partner) pair for a new invitation */
    public static function closedValues(): array
    {
        return [self::WithdrawnByAdmin->value, self::Expired->value];
    }
}
