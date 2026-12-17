<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Domain;

/** `customer_decisions.kind` (console decision kinds, M2 spec § 1.3). */
enum DecisionKind: string
{
    case Viewed = 'viewed';
    case ClarificationRequested = 'clarification_requested';
    case ModificationRequested = 'modification_requested';
    case Accepted = 'accepted';
    case PartiallyAccepted = 'partially_accepted';
    case Declined = 'declined';

    public function isAcceptance(): bool
    {
        return $this === self::Accepted || $this === self::PartiallyAccepted;
    }

    /** App kind code (`/app`, spec § 4.7). */
    public function appKind(): string
    {
        return match ($this) {
            self::Viewed => 'viewed',
            self::ClarificationRequested => 'clarify',
            self::ModificationRequested => 'modify',
            self::Accepted => 'accept',
            self::PartiallyAccepted => 'partial',
            self::Declined => 'decline',
        };
    }

    /** From an app kind code; null when unknown. */
    public static function fromAppKind(string $kind): ?self
    {
        return match ($kind) {
            'viewed' => self::Viewed,
            'clarify' => self::ClarificationRequested,
            'modify' => self::ModificationRequested,
            'accept' => self::Accepted,
            'partial' => self::PartiallyAccepted,
            'decline' => self::Declined,
            default => null,
        };
    }
}
