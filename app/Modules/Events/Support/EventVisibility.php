<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff record visibility, `canSeeEvent` (M1 spec § 1.6, design § 7):
 *
 *   1. `events.view.all` → every event;
 *   2. `events.view.assigned` → events assigned to the user;
 *   3. `payments.verify` / `settlements.prepare` → events with a payment or
 *      settlement the user can work on (none exist in M1, so nothing).
 *
 * Customer-created drafts are invisible to staff (decision 1). Events out of
 * scope are 404 "Event not found." (never 403); service requests inherit
 * their event's visibility.
 */
final class EventVisibility
{
    public function canSee(User $user, Event $event): bool
    {
        if ($event->isCustomerDraft()) {
            return false;
        }
        if ($user->hasAnyPermission('events.view.all')) {
            return true;
        }

        return $user->hasAnyPermission('events.view.assigned') && $event->assigned_executive_id === $user->id;
    }

    /**
     * Restricts a query on `events` to the events `$user` can see.
     *
     * @template TQuery of BuilderContract
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function scope(BuilderContract $query, User $user): BuilderContract
    {
        $query->where(fn ($q) => $q->where('events.is_draft', false)->orWhereNotNull('events.created_by_staff_id'));

        if ($user->hasAnyPermission('events.view.all')) {
            return $query;
        }
        if ($user->hasAnyPermission('events.view.assigned')) {
            $query->where('events.assigned_executive_id', $user->id);

            return $query;
        }

        // Rule 3 (payments / settlements) has no records before M3.
        $query->whereRaw('1 = 0');

        return $query;
    }

    /** `requireEventAccess`: loads a visible event (optionally locked) or fails with 404. */
    public function findOrFail(string $id, User $user, bool $lock = false): Event
    {
        /** @var Builder<Event> $query */
        $query = Event::query()->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $event = $query->first();
        if ($event === null || ! $this->canSee($user, $event)) {
            throw new HttpException(404, Event::NOT_FOUND);
        }

        return $event;
    }

    /** A service request on a visible event, or 404 "Service request not found." / "Event not found.". */
    public function findServiceRequestOrFail(string $id, User $user): ServiceRequest
    {
        $sr = ServiceRequest::query()->find($id);
        if ($sr === null) {
            throw new HttpException(404, ServiceRequest::NOT_FOUND);
        }
        $this->findOrFail($sr->event_id, $user);

        return $sr;
    }
}
