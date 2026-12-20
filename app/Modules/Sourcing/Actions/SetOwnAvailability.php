<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /partner/availability/{date}` `{kind, note?, capacity?}` (mock
 * `setOwnAvailability`, M2 spec § 4.3). The partner's mark for the date is
 * replaced; `available` removes it. Dates before today (IST) are refused
 * (addition). Blocking a date with active bookings (not cancelled or
 * completed) → 409 and a capacity below the day's bookings → 422 (M3).
 * Audit `partner.availability_changed` (entity partner).
 */
final class SetOwnAvailability
{
    public const PAST = 'Choose today or a later date.';

    public const KINDS = ['available', 'blocked', 'partial', 'capacity'];

    public const MAX_CAPACITY = 50;

    public function __invoke(ServicePartner $partner, string $date, mixed $kind, mixed $note, mixed $capacity, User $actor): void
    {
        if (! BusinessDate::isIsoDate($date)) {
            throw Errors::invalid(['date' => ['Use the format yyyy-MM-dd.']], 'Use the format yyyy-MM-dd.');
        }
        if ($date < BusinessDate::today()) {
            throw Errors::invalid(['date' => [self::PAST]], self::PAST);
        }
        if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
            throw Errors::invalid(['kind' => ['Choose available, blocked, partial or capacity']]);
        }
        if ($note !== null && ! is_string($note)) {
            throw Errors::invalid(['note' => ['Enter text']]);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 500) {
            throw Errors::invalid(['note' => ['Use at most 500 characters']]);
        }

        DB::transaction(function () use ($partner, $date, $kind, $note, $capacity, $actor): void {
            ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            $bookings = self::bookingsOn($partner->id, $date);
            if ($kind === 'blocked' && $bookings > 0) {
                throw Errors::conflict("You have {$bookings} booking(s) on {$date}. Contact CatApp to change a confirmed booking instead of blocking the date.");
            }
            $cap = null;
            if ($kind === 'capacity') {
                if (! is_int($capacity) || $capacity < 0 || $capacity > self::MAX_CAPACITY) {
                    throw Errors::invalid(['capacity' => ['Use a whole number from 0 to 50']], 'Capacity must be a whole number from 0 to 50.');
                }
                if ($capacity < $bookings) {
                    $message = "Capacity cannot be lower than your {$bookings} booking(s) that day.";
                    throw Errors::invalid(['capacity' => [$message]], $message);
                }
                $cap = $capacity;
            }

            $before = PartnerAvailability::query()->where('partner_id', $partner->id)->whereDate('date', $date)->first();
            PartnerAvailability::query()->where('partner_id', $partner->id)->whereDate('date', $date)->delete();
            if ($kind !== 'available') {
                $mark = new PartnerAvailability;
                $mark->partner_id = $partner->id;
                $mark->date = Carbon::parse($date);
                $mark->kind = AvailabilityKind::from($kind);
                $mark->note = $note !== '' ? $note : null;
                $mark->capacity = $cap;
                $mark->save();
            }

            Audit::record(
                'partner.availability_changed',
                $partner,
                before: $before?->toApi(),
                after: ['date' => $date, 'kind' => $kind, 'note' => $note !== '' ? $note : null, 'capacity' => $cap],
                actor: $actor,
                entityLabel: $partner->reference,
            );
        });
    }

    /** Active (not cancelled or completed) bookings of the partner on the date (M3 spec § 4.2). */
    public static function bookingsOn(string $partnerId, string $date): int
    {
        return PartnerBookings::countOnDate($partnerId, $date);
    }
}
