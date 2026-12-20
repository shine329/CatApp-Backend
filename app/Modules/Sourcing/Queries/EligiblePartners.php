<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Queries;

use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Events\Domain\Eligibility;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Support\PartnerStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `GET /admin/service-requests/{id}/eligible-partners` (mock `eligibleFor`,
 * M2 spec § 4.2): every partner offering the service (any status),
 * evaluated with the M1 eligibility rules for the event's city and date
 * (minus the partner's bookings holding that date, M3). Sorted eligible first, then `distanceKm`
 * ascending (null last), then rating descending (no rating = 0); ties keep
 * the partners' creation order.
 */
final class EligiblePartners
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return list<array<string, mixed>> console `EligibilityView[]` */
    public function __invoke(string $serviceRequestId, User $viewer): array
    {
        $sr = $this->visibility->findServiceRequestOrFail($serviceRequestId, $viewer);
        /** @var Event $event */
        $event = Event::query()->findOrFail($sr->event_id);

        /** @var Collection<int, ServicePartner> $candidates */
        $candidates = ServicePartner::query()
            ->with('services')
            ->whereHas('services', fn (Builder $q) => $q->where('service_category_id', $sr->service_category_id))
            ->orderBy('created_at')->orderBy('id')
            ->get();
        if ($candidates->isEmpty()) {
            return [];
        }
        $date = $event->dateString();
        $availability = $date === null ? new Collection : PartnerAvailability::query()
            ->whereIn('partner_id', $candidates->modelKeys())->whereDate('date', $date)->get();

        /** @var list<string> $invited */
        $invited = DB::table('quotation_requests')
            ->where('service_request_id', $sr->id)
            ->whereNotIn('status', InvitationStatus::closedValues())
            ->pluck('partner_id')->map(fn ($id): string => (string) $id)->all();
        $stats = PartnerStats::forMany(array_values(array_map(strval(...), $candidates->modelKeys())));
        $taken = $date === null ? [] : PartnerBookings::capacityOnDate(array_values(array_map(strval(...), $candidates->modelKeys())), $date);

        $rows = [];
        foreach (Eligibility::evaluate($sr->service_category_id, $event->location, $date, $candidates, $availability, $taken, EventCoordinates::point($event)) as $i => $r) {
            $p = $r['partner'];
            $rows[] = [
                'row' => [
                    'partnerId' => $p->id,
                    'businessName' => $p->business_name,
                    'city' => $p->city,
                    'eligible' => $r['eligible'],
                    'reasons' => $r['reasons'],
                    'warnings' => $r['warnings'],
                    'alreadyInvited' => in_array($p->id, $invited, true),
                    'rating' => $stats[$p->id]['rating'],
                    'responseRate' => $stats[$p->id]['responseRate'],
                    'bookingsOnDate' => $r['bookingsOnDate'],
                    'capacityOnDate' => $r['capacityOnDate'],
                    'distanceKm' => $r['distanceKm'],
                ],
                'index' => $i,
            ];
        }
        // Eligible first; then nearest (no distance last); then rating; then creation order.
        $distance = fn (array $r): array => [$r['row']['distanceKm'] === null, $r['row']['distanceKm'] ?? 0.0];
        usort($rows, fn (array $a, array $b): int => [(int) $b['row']['eligible'], $distance($a), $b['row']['rating'] ?? 0.0, $a['index']]
            <=> [(int) $a['row']['eligible'], $distance($b), $a['row']['rating'] ?? 0.0, $b['index']]);

        return array_map(fn (array $r): array => $r['row'], $rows);
    }
}
