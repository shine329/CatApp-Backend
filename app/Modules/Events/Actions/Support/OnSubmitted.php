<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Support;

use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Events\Domain\Eligibility;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * `onSubmitted` (spec § 6.9), for staff and app submissions, inside the
 * submitting transaction:
 *
 *   1. `event_request` notification to active internal `events.assign` holders;
 *   2. automatic task `assign:{eventId}` (high, due in 4 hours);
 *   3. "upcoming opportunity" previews (`quotation_request`) to the active users
 *      of every eligible partner, per service request — no customer details.
 */
final class OnSubmitted
{
    public function __construct(private readonly AutoTasks $tasks) {}

    public function __invoke(Event $event, ?User $actor): void
    {
        $date = $event->dateString();
        $ref = (string) $event->reference;

        Outbox::toUsers(
            Outbox::EVENT_REQUEST,
            PermissionHolders::activeInternalUserIds('events.assign'),
            "New event request {$ref}",
            "{$event->name} · {$event->location}".($date !== null ? " · {$date}" : ''),
            "/app/events/{$event->id}",
            "event_request:{$event->id}",
            $actor,
            ['eventId' => $event->id],
        );

        $this->tasks->open(
            "assign:{$event->id}",
            "Assign executive for {$ref}",
            $event->name,
            $event->id,
            ['type' => 'event', 'id' => $event->id, 'label' => $ref],
            null,
            Priority::High,
            4,
        );

        $this->previews($event, $actor);
    }

    private function previews(Event $event, ?User $actor): void
    {
        $date = $event->dateString();
        $srs = ServiceRequest::query()->where('event_id', $event->id)->whereNull('cancelled_at')->orderBy('sort_order')->get();
        if ($srs->isEmpty()) {
            return;
        }
        $categoryName = ($event->category_id !== null ? (CatalogNames::eventCategories([$event->category_id])[$event->category_id] ?? null) : null) ?? 'Event';
        $serviceNames = CatalogNames::services(array_values($srs->map(fn (ServiceRequest $sr): string => $sr->service_category_id)->all()));

        foreach ($srs as $sr) {
            /** @var Collection<int, ServicePartner> $candidates */
            $candidates = ServicePartner::query()
                ->with('services')
                ->where('verification_status', VerificationStatus::Verified->value)
                ->where('account_status', AccountStatus::Active->value)
                ->whereHas('services', fn (Builder $q) => $q->where('service_category_id', $sr->service_category_id))
                ->orderBy('id')
                ->get();
            if ($candidates->isEmpty()) {
                continue;
            }
            $availability = $date === null ? new Collection : PartnerAvailability::query()
                ->whereIn('partner_id', $candidates->modelKeys())
                ->whereDate('date', $date)
                ->get();

            $service = $serviceNames[$sr->service_category_id] ?? $sr->service_category_id;
            $body = $categoryName
                .($date !== null ? " on {$date}" : '')
                .($event->guest_count !== null && $event->guest_count > 0 ? " · {$event->guest_count} guests" : '')
                .'. CatApp will send details if you are shortlisted.';

            foreach (Eligibility::evaluate($sr->service_category_id, $event->location, $date, $candidates, $availability, $date === null ? [] : PartnerBookings::capacityOnDate(array_values(array_map(strval(...), $candidates->modelKeys())), $date), EventCoordinates::point($event)) as $result) {
                if (! $result['eligible']) {
                    continue;
                }
                $partner = $result['partner'];
                /** @var list<string> $users */
                $users = User::query()->where('partner_id', $partner->id)->where('status', UserStatus::Active->value)->orderBy('id')->pluck('id')->all();
                Outbox::toUsers(
                    Outbox::QUOTATION_REQUEST,
                    $users,
                    "New {$service} enquiry in {$event->location}",
                    $body,
                    null,
                    "preview:{$sr->id}:{$partner->id}",
                    $actor,
                    ['serviceRequestId' => $sr->id],
                );
            }
        }
    }
}
