<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

/** Rows of `partner_verifications` (console `PartnerVerification.action`). */
enum VerificationAction: string
{
    case Submitted = 'submitted';
    case ReviewStarted = 'review_started';
    case InfoRequested = 'info_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';
    case Reactivated = 'reactivated';

    /**
     * Actions staff can take through `POST /admin/partners/{id}/verification`.
     *
     * @return list<self>
     */
    public static function staffActions(): array
    {
        return array_values(array_filter(self::cases(), fn (self $a): bool => $a !== self::Submitted));
    }

    public function needsNote(): bool
    {
        return in_array($this, [self::InfoRequested, self::Rejected, self::Suspended], true);
    }

    /** "review_started" → "review started" (only the first underscore, as the mock). */
    public function label(): string
    {
        $pos = strpos($this->value, '_');

        return $pos === false ? $this->value : substr_replace($this->value, ' ', $pos, 1);
    }
}
