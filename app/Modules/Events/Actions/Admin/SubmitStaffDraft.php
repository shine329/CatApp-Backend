<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Actions\Support\CustomerTouch;
use App\Modules\Events\Actions\Support\OnSubmitted;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/submit` (mock `submitDraft`, spec § 6.5): access →
 * not a draft 409 → submit validation (§ 6.4) → submitted, customer-visible
 * activity, audit `event.submitted`, `onSubmitted`, then the assignment
 * workflow for the intended owner recorded on the draft; customer lead →
 * active; recompute.
 */
final class SubmitStaffDraft
{
    public const ALREADY = 'This event was already submitted.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly OnSubmitted $onSubmitted,
        private readonly AssignEvents $assign,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): Event
    {
        return DB::transaction(function () use ($id, $actor): Event {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if (! $event->is_draft) {
                throw Errors::conflict(self::ALREADY);
            }

            $this->validate($event);

            $owner = $event->assigned_executive_id !== null ? User::query()->find($event->assigned_executive_id) : null;
            $event->is_draft = false;
            $event->submitted_at = Carbon::now();
            $event->assigned_executive_id = null;
            $event->save();

            EventActivity::record($event->id, 'event', $event->id, 'Event request submitted', null, ActivityActor::staff($actor), internal: false);
            Audit::record('event.submitted', $event, entityLabel: $event->label());
            ($this->onSubmitted)($event, $actor);

            if ($owner !== null) {
                $this->assign->assign($event, $owner, $actor);
            }
            CustomerTouch::interacted($event->customer_id, true);
            $this->status->refresh($event);

            return $event->refresh();
        });
    }

    private function validate(Event $event): void
    {
        $errors = [];
        if (trim($event->name) === '') {
            $errors['name'] = ['Event name is required'];
        }
        if ($event->category_id === null) {
            $errors['categoryId'] = ['Choose an event type'];
        }

        $services = [];
        foreach (ServiceRequest::query()->with('category')->where('event_id', $event->id)->whereNull('cancelled_at')->orderBy('sort_order')->get() as $sr) {
            $services[] = ['service' => $sr->category, 'answers' => $sr->answers, 'notes' => $sr->notes];
        }
        $errors = [...$errors, ...StaffEventInput::submitErrors($event->location, $event->dateString(), $event->guest_count, $services)];

        if ($errors !== []) {
            throw Errors::invalid($errors);
        }
    }
}
