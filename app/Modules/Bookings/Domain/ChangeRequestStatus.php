<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Domain;

use App\Shared\StateMachine\TransitionalEnum;

/**
 * Customer change request status (spec § 2.3): submitted → in review →
 * approved | declined; staff may also decide straight from submitted.
 */
enum ChangeRequestStatus: string implements TransitionalEnum
{
    case Submitted = 'submitted';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Declined = 'declined';

    /** Message entity for `StateMachine::assert`. */
    public const ENTITY = 'change request';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Submitted => [self::InReview, self::Approved, self::Declined],
            self::InReview => [self::Approved, self::Declined],
            self::Approved, self::Declined => [],
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Submitted || $this === self::InReview;
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return [self::Submitted->value, self::InReview->value];
    }
}
