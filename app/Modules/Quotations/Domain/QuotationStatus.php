<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Domain;

use App\Shared\StateMachine\TransitionalEnum;

/** Console `QuotationStatus` with `QUOTATION_TRANSITIONS` (M2 spec § 2.2). */
enum QuotationStatus: string implements TransitionalEnum
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case RevisionRequested = 'revision_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Superseded = 'superseded';
    case Expired = 'expired';

    /** Message entity for `StateMachine::assert`. */
    public const ENTITY = 'quotation';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Withdrawn],
            self::Submitted => [self::UnderReview, self::RevisionRequested, self::Approved, self::Rejected, self::Withdrawn, self::Expired, self::Superseded],
            self::UnderReview => [self::RevisionRequested, self::Approved, self::Rejected, self::Withdrawn, self::Expired, self::Superseded],
            self::RevisionRequested => [self::Submitted, self::Withdrawn, self::Expired, self::Superseded],
            self::Approved => [self::Submitted, self::RevisionRequested, self::Superseded, self::Withdrawn, self::Expired],
            self::Rejected, self::Withdrawn, self::Superseded, self::Expired => [],
        };
    }

    /**
     * Console `OPEN_QUOTATION_STATUSES`.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Submitted->value, self::UnderReview->value];
    }

    /** @return list<string> statuses the daily expiry job considers */
    public static function expirableValues(): array
    {
        return [self::Submitted->value, self::UnderReview->value, self::RevisionRequested->value, self::Approved->value];
    }

    public function isClosed(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
