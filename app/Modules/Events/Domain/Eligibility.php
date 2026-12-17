<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Domain\Coverage;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Geo\GeoPoint;
use Illuminate\Support\Collection;

/**
 * Port of the console `evaluateEligibility` (core/domain/eligibility.ts, spec
 * § 6.10). A partner is eligible when verified and active, offering the
 * service, covering the event (Coverage: within a service area's radius when
 * the event and area have coordinates, else the city name, case-insensitive;
 * `distanceKm` is reported) and having capacity on the date (daily capacity or the
 * per-date override, minus bookings holding that date).
 *
 * Bookings arrive in M3; until then `bookingsOnDate` is 0 unless the caller
 * passes counts.
 *
 * @phpstan-type Result array{partner: ServicePartner, eligible: bool, reasons: list<string>, warnings: list<string>, bookingsOnDate: int, capacityOnDate: int, distanceKm: float|null}
 */
final class Eligibility
{
    /** Booking statuses that occupy a partner's capacity on a date (console `CAPACITY_STATUSES`). */
    public const CAPACITY_STATUSES = [
        'confirmation_pending', 'partner_confirmation_pending', 'customer_payment_pending', 'confirmed', 'preparation', 'in_progress', 'reschedule_requested',
    ];

    /**
     * @param  iterable<ServicePartner>  $partners  with `services` loaded
     * @param  Collection<int, PartnerAvailability>  $availability  marks of these partners on `$date`
     * @param  array<string, int>  $bookingsOnDate  partner id => bookings in CAPACITY_STATUSES on `$date`
     * @return list<Result>
     */
    public static function evaluate(string $serviceCategoryId, string $city, ?string $date, iterable $partners, Collection $availability, array $bookingsOnDate = [], ?GeoPoint $point = null): array
    {
        $out = [];
        foreach ($partners as $p) {
            $reasons = [];
            $warnings = [];
            if ($p->verification_status !== VerificationStatus::Verified) {
                $reasons[] = 'Not verified';
            }
            if ($p->account_status !== AccountStatus::Active) {
                $reasons[] = "Account {$p->account_status->value}";
            }
            if (! $p->services->contains(fn (PartnerService $s): bool => $s->service_category_id === $serviceCategoryId)) {
                $reasons[] = 'Does not offer this service';
            }
            $coverage = Coverage::of($p, $city, $point);
            if (! $coverage['covers']) {
                $reasons[] = "Does not cover {$city}";
            }

            $taken = 0;
            $capacity = $p->daily_capacity;
            if ($date !== null) {
                $marks = $availability->filter(fn (PartnerAvailability $a): bool => $a->partner_id === $p->id && $a->date->toDateString() === $date);
                if ($marks->contains(fn (PartnerAvailability $a): bool => $a->kind === AvailabilityKind::Blocked)) {
                    $reasons[] = 'Blocked this date';
                }
                $cap = $marks->first(fn (PartnerAvailability $a): bool => $a->kind === AvailabilityKind::Capacity);
                if ($cap !== null && $cap->capacity !== null) {
                    $capacity = $cap->capacity;
                }
                $partial = $marks->first(fn (PartnerAvailability $a): bool => $a->kind === AvailabilityKind::Partial);
                if ($partial !== null) {
                    $warnings[] = 'Partial availability: '.($partial->note ?? 'limited hours');
                }
                $taken = $bookingsOnDate[$p->id] ?? 0;
                if ($taken >= $capacity) {
                    $reasons[] = "Fully booked ({$taken}/{$capacity})";
                } elseif ($taken > 0) {
                    $warnings[] = "{$taken} of {$capacity} slots taken";
                }
            } else {
                $warnings[] = 'Event date not decided — availability unknown';
            }

            $out[] = [
                'partner' => $p,
                'eligible' => $reasons === [],
                'reasons' => $reasons,
                'warnings' => $warnings,
                'bookingsOnDate' => $taken,
                'capacityOnDate' => $capacity,
                'distanceKm' => $coverage['distanceKm'],
            ];
        }

        return $out;
    }
}
