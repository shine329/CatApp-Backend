<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\VenueKind;
use App\Modules\Events\Http\Admin\CatEventPresenter;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Integration\InvitationLifecycle;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `PATCH /admin/events/{id}` (mock `updateEvent`, spec § 6.5 "Edit"):
 * access → version (required: 428/400/409) → open (409) → field checks →
 * a changed date may not be in the past (422). Only changed allow-listed
 * keys are written; nothing changed returns the event as is. Audit
 * `event.updated` (before/after, reason), internal activity "Event details
 * changed". Material keys (date, guest count, location and its point, setting) append a
 * material revision to every active service request and notify the partners
 * invited to it (M2 spec § 7.6). Decision 13: the app-only fields are editable.
 */
final class UpdateEvent
{
    public const CLOSED = 'Closed or cancelled events cannot be edited.';

    private const MATERIAL = ['date', 'guestCount', 'location', 'locationLat', 'locationLng', 'setting'];

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(Request $request, string $id, User $actor): Event
    {
        $event = $this->visibility->findOrFail($id, $actor);
        VersionCheck::assert($request, $event, required: true);
        if (! $event->isOpen()) {
            throw Errors::conflict(self::CLOSED);
        }

        /** @var array<string, mixed> $body */
        $body = $request->json()->all();
        $reason = StaffEventInput::str($body['reason'] ?? null);
        if (mb_strlen($reason) > 1000) {
            throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
        }
        $patch = $this->parse($body);

        return DB::transaction(function () use ($event, $patch, $reason, $actor, $request): Event {
            /** @var Event $e */
            $e = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            VersionCheck::assert($request, $e, required: true);

            $before = CatEventPresenter::present($e, []);
            $changed = [];
            foreach ($patch as $key => $value) {
                $current = $key === 'budget' ? $before['budget'] : ($before[$key] ?? null);
                if (self::same($current, $value)) {
                    continue;
                }
                $changed[$key] = $value;
            }
            // New text without a new point: the old point described the old text.
            if (array_key_exists('location', $changed) && ! array_key_exists('locationLat', $patch)) {
                foreach (EventCoordinates::KEYS as $k) {
                    if (($before[$k] ?? null) !== null) {
                        $changed[$k] = null;
                    }
                }
            }
            if ($changed === []) {
                return $e;
            }
            if (array_key_exists('date', $changed) && is_string($changed['date']) && $changed['date'] < BusinessDate::today()) {
                throw Errors::invalid(['date' => ['In the past']], 'Event date cannot be in the past.');
            }

            foreach ($changed as $key => $value) {
                $this->apply($e, $key, $value);
            }
            $e->save();

            $after = CatEventPresenter::present($e, []);
            $auditBefore = [];
            $auditAfter = [];
            foreach (array_keys($changed) as $key) {
                $auditBefore[$key] = $before[$key] ?? null;
                $auditAfter[$key] = $after[$key] ?? null;
            }
            $keys = implode(', ', array_keys($changed));
            Audit::record('event.updated', $e, before: $auditBefore, after: $auditAfter, reason: $reason !== '' ? $reason : null, entityLabel: $e->label());
            EventActivity::record($e->id, 'event', $e->id, 'Event details changed', $reason !== '' ? "{$keys} — {$reason}" : $keys, ActivityActor::staff($actor));

            $material = array_values(array_intersect(array_keys($changed), self::MATERIAL));
            if ($material !== []) {
                foreach (ServiceRequest::query()->where('event_id', $e->id)->whereNull('cancelled_at')->get() as $sr) {
                    $why = 'Event details changed: '.implode(', ', array_keys($changed));
                    $revision = ServiceRequests::appendRevision($sr, $sr->answers, $sr->notes, ChangedBy::staff($actor), $why, true);
                    InvitationLifecycle::requirementsChanged($sr, $why, $revision->version, $actor);
                }
            }

            $this->status->refresh($e);

            return $e->refresh();
        });
    }

    /**
     * Allow-listed keys present in the body, parsed to their API form.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function parse(array $b): array
    {
        $out = [];
        $errors = [];
        $text = function (string $key, int $max, bool $nullable, bool $required = false) use ($b, &$out, &$errors): void {
            if (! array_key_exists($key, $b)) {
                return;
            }
            $v = $b[$key];
            if ($v !== null && ! is_string($v)) {
                $errors[$key] = ['Enter text'];

                return;
            }
            $v = trim((string) $v);
            if ($required && $v === '') {
                $errors[$key] = [$key === 'name' ? 'Event name is required' : 'This field is required'];
            } elseif (mb_strlen($v) > $max) {
                $errors[$key] = ["Use at most {$max} characters"];
            } else {
                $out[$key] = $nullable && $v === '' ? null : $v;
            }
        };
        $bool = function (string $key) use ($b, &$out, &$errors): void {
            if (! array_key_exists($key, $b)) {
                return;
            }
            if (! is_bool($b[$key])) {
                $errors[$key] = ['Choose true or false'];
            } else {
                $out[$key] = $b[$key];
            }
        };

        $text('name', 160, false, true);
        $text('location', 200, false);
        $text('venueName', 160, true);
        $text('description', 5000, false);
        $text('customerVisibleNotes', 2000, true);
        $text('customCategoryName', 120, true);
        $text('venueAddress', 500, false);
        $text('otherServicesNote', 2000, false);
        $bool('dateFlexible');
        $bool('dateUndecided');
        $bool('locationUndecided');
        $bool('needsServiceHelp');
        [$coordinates, $coordinateErrors] = EventCoordinates::parse($b);
        $errors = [...$errors, ...$coordinateErrors];
        if ($coordinates !== null) {
            $out = [...$out, ...$coordinates];
        }

        if (array_key_exists('date', $b)) {
            $d = $b['date'];
            if ($d === null || $d === '') {
                $out['date'] = null;
            } elseif (! BusinessDate::isIsoDate($d)) {
                $errors['date'] = ['Choose a valid date'];
            } else {
                $out['date'] = $d;
            }
        }
        foreach (['startTime', 'endTime'] as $k) {
            if (array_key_exists($k, $b)) {
                $t = $b[$k];
                if ($t === null || $t === '') {
                    $out[$k] = null;
                } elseif (! BusinessDate::isTime($t)) {
                    $errors[$k] = ['Use the format HH:mm'];
                } else {
                    $out[$k] = $t;
                }
            }
        }
        if (array_key_exists('guestCount', $b)) {
            $g = $b['guestCount'];
            if ($g === null || $g === '') {
                $out['guestCount'] = null;
            } elseif (! is_int($g) || $g < 1 || $g > StaffEventInput::MAX_GUESTS) {
                $errors['guestCount'] = ['Guest count must be 1–100,000'];
            } else {
                $out['guestCount'] = $g;
            }
        }
        if (array_key_exists('setting', $b)) {
            $s = is_string($b['setting']) ? EventSetting::tryFrom($b['setting']) : null;
            if ($s === null) {
                $errors['setting'] = ['Choose indoor, outdoor, both or undecided'];
            } else {
                $out['setting'] = $s->value;
            }
        }
        if (array_key_exists('priority', $b)) {
            $p = is_string($b['priority']) ? Priority::tryFrom($b['priority']) : null;
            if ($p === null) {
                $errors['priority'] = ['Choose low, normal, high or urgent'];
            } else {
                $out['priority'] = $p->value;
            }
        }
        if (array_key_exists('venueKind', $b)) {
            $k = VenueKind::parse($b['venueKind']);
            if ($k === null) {
                $errors['venueKind'] = ['Choose a venue option'];
            } else {
                $out['venueKind'] = $k->value;
            }
        }
        if (array_key_exists('budget', $b)) {
            [$budget, $error] = StaffEventInput::budget($b['budget']);
            if ($error !== null) {
                $errors['budget'] = [$error];
            } else {
                $out['budget'] = array_filter([
                    'mode' => $budget['mode']->value,
                    'amount' => $budget['amount'],
                    'rangeMin' => $budget['min'],
                    'rangeMax' => $budget['max'],
                    'flexible' => $budget['flexible'],
                ], fn ($v) => $v !== null);
            }
        }
        if (array_key_exists('preferences', $b)) {
            $p = StaffEventInput::preferences($b['preferences']);
            if ($p === null) {
                $errors['preferences'] = ['Use up to 30 preferences of at most 60 characters'];
            } else {
                $out['preferences'] = $p;
            }
        }
        if (array_key_exists('alternativeDates', $b)) {
            $dates = $b['alternativeDates'];
            if (! is_array($dates) || ! array_is_list($dates) || count($dates) > 10 || array_filter($dates, fn ($d) => ! BusinessDate::isIsoDate($d)) !== []) {
                $errors['alternativeDates'] = ['Send up to 10 dates as yyyy-MM-dd'];
            } else {
                $out['alternativeDates'] = array_values(array_unique($dates));
            }
        }

        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        return $out;
    }

    private function apply(Event $e, string $key, mixed $v): void
    {
        match ($key) {
            'name' => $e->name = (string) $v,
            'date' => $e->date = is_string($v) ? Carbon::parse($v) : null,
            'dateFlexible' => $e->date_flexible = (bool) $v,
            'startTime' => $e->start_time = is_string($v) ? $v : null,
            'endTime' => $e->end_time = is_string($v) ? $v : null,
            'guestCount' => $e->guest_count = is_int($v) ? $v : null,
            'location' => $e->location = (string) $v,
            'locationLat' => $e->location_lat = is_float($v) ? $v : null,
            'locationLng' => $e->location_lng = is_float($v) ? $v : null,
            'locationPlaceId' => $e->location_place_id = is_string($v) ? $v : null,
            'venueName' => $e->venue_name = is_string($v) ? $v : null,
            'setting' => $e->setting = EventSetting::from((string) $v),
            'description' => $e->description = (string) $v,
            'preferences' => $e->preferences = is_array($v) ? array_values($v) : [],
            'priority' => $e->priority = Priority::from((string) $v),
            'customerVisibleNotes' => $e->customer_visible_notes = is_string($v) ? $v : null,
            'customCategoryName' => $e->custom_category_name = is_string($v) ? $v : null,
            'dateUndecided' => $e->date_undecided = (bool) $v,
            'alternativeDates' => $e->alternative_dates = is_array($v) ? array_values($v) : [],
            'locationUndecided' => $e->location_undecided = (bool) $v,
            'venueKind' => $e->venue_kind = VenueKind::from((string) $v),
            'venueAddress' => $e->venue_address = (string) $v,
            'otherServicesNote' => $e->other_services_note = (string) $v,
            'needsServiceHelp' => $e->needs_service_help = (bool) $v,
            'budget' => $this->applyBudget($e, is_array($v) ? $v : []),
            default => null,
        };
    }

    /** @param array<string, mixed> $b */
    private function applyBudget(Event $e, array $b): void
    {
        $e->budget_mode = BudgetMode::from((string) ($b['mode'] ?? 'undecided'));
        $e->budget_amount = isset($b['amount']) && is_int($b['amount']) ? $b['amount'] : null;
        $e->budget_min = isset($b['rangeMin']) && is_int($b['rangeMin']) ? $b['rangeMin'] : null;
        $e->budget_max = isset($b['rangeMax']) && is_int($b['rangeMax']) ? $b['rangeMax'] : null;
        $e->budget_flexible = (bool) ($b['flexible'] ?? true);
    }

    /** JSON equality, as the mock compares (`JSON.stringify`). */
    private static function same(mixed $a, mixed $b): bool
    {
        return json_encode($a) === json_encode($b);
    }
}
