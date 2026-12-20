<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Domain;

use App\Shared\StateMachine\TransitionalEnum;

/**
 * Booking status with the M3 transition table (spec § 4; console
 * `BOOKING_TRANSITIONS` without `customer_payment_pending`, user decision
 * U3). `cancellation_requested` may go back to any status it was requested
 * from (decline restores `status_before_cancellation`); `disputed` may move
 * to `cancellation_requested` (spec § 9.2).
 */
enum BookingStatus: string implements TransitionalEnum
{
    case ConfirmationPending = 'confirmation_pending';
    case PartnerConfirmationPending = 'partner_confirmation_pending';
    case Confirmed = 'confirmed';
    case Preparation = 'preparation';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case RescheduleRequested = 'reschedule_requested';
    case CancellationRequested = 'cancellation_requested';
    case Cancelled = 'cancelled';
    case Disputed = 'disputed';

    /** Message entity for `StateMachine::assert`. */
    public const ENTITY = 'booking';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::ConfirmationPending => [self::PartnerConfirmationPending, self::Confirmed, self::CancellationRequested, self::Cancelled],
            self::PartnerConfirmationPending => [self::ConfirmationPending, self::Confirmed, self::CancellationRequested, self::Cancelled],
            self::Confirmed => [self::Preparation, self::InProgress, self::RescheduleRequested, self::CancellationRequested, self::Disputed, self::Completed],
            self::Preparation => [self::InProgress, self::RescheduleRequested, self::CancellationRequested, self::Disputed, self::Completed],
            self::InProgress => [self::Completed, self::Disputed],
            self::Completed => [self::Disputed],
            self::RescheduleRequested => [self::Confirmed, self::CancellationRequested, self::Cancelled],
            self::CancellationRequested => [self::Confirmed, self::Preparation, self::RescheduleRequested, self::PartnerConfirmationPending, self::ConfirmationPending, self::Disputed, self::Cancelled],
            self::Disputed => [self::Confirmed, self::Completed, self::CancellationRequested],
            self::Cancelled => [],
        };
    }

    /** Not cancelled and not completed (app `isActive`; partner availability counts). */
    public function isActive(): bool
    {
        return $this !== self::Cancelled && $this !== self::Completed;
    }

    /** Console `CONFIRMED_LIKE`: confirmed, preparation, in progress, completed. */
    public function confirmedLike(): bool
    {
        return in_array($this->value, self::confirmedLikeValues(), true);
    }

    /** Console `CAPACITY_STATUSES`: the booking occupies the partner's capacity on its date. */
    public function capacityHolding(): bool
    {
        return in_array($this->value, self::capacityValues(), true);
    }

    /** Before staff confirmation (partner reconfirmation applies). */
    public function isPending(): bool
    {
        return $this === self::ConfirmationPending || $this === self::PartnerConfirmationPending;
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_values(array_map(
            fn (self $s): string => $s->value,
            array_filter(self::cases(), fn (self $s): bool => $s->isActive()),
        ));
    }

    /** @return list<string> */
    public static function confirmedLikeValues(): array
    {
        return [self::Confirmed->value, self::Preparation->value, self::InProgress->value, self::Completed->value];
    }

    /** @return list<string> */
    public static function capacityValues(): array
    {
        return [
            self::ConfirmationPending->value, self::PartnerConfirmationPending->value, self::Confirmed->value,
            self::Preparation->value, self::InProgress->value, self::RescheduleRequested->value,
        ];
    }

    /** @return list<string> */
    public static function pendingValues(): array
    {
        return [self::ConfirmationPending->value, self::PartnerConfirmationPending->value];
    }

    /** Console label (lbl:73–85). */
    public function label(): string
    {
        return match ($this) {
            self::ConfirmationPending => 'Confirmation pending',
            self::PartnerConfirmationPending => 'Partner to confirm',
            self::Confirmed => 'Confirmed',
            self::Preparation => 'Preparation',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::RescheduleRequested => 'Reschedule requested',
            self::CancellationRequested => 'Cancellation requested',
            self::Cancelled => 'Cancelled',
            self::Disputed => 'Disputed',
        };
    }

    /** "confirmation pending" — the value with spaces, as messages and revisions write it. */
    public function words(): string
    {
        return str_replace('_', ' ', $this->value);
    }
}
