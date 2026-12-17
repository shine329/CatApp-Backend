<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Customers\Queries\DuplicateCustomers;
use App\Modules\Customers\Support\CustomerFields;
use App\Modules\Customers\Support\StaffDirectory;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\CustomerTouch;
use App\Modules\Events\Actions\Support\OnSubmitted;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\User;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/events` (mock `createEvent`, spec § 6.5 "Create on behalf"):
 *
 *   1. validate (§ 6.4, draft or submit rules);
 *   2. assignment permission: `assignedExecutiveId` needs `events.assign`, or
 *      must be the caller holding `events.view.assigned` (403 otherwise); with
 *      none given, a care executive (assigned view only, no assign) takes it;
 *   3. customer: `customerId` (404 / 409 merged) or `newCustomer` (409 on a
 *      live customer with the phone; otherwise created via Customers);
 *   4. insert (reference now, drafts too); 5. service requests with revision 1;
 *   6. attachments; 7. customer interaction (+ lead → active on submit);
 *   8. activity; 9. internal note; 10. audit `event.created`;
 *   11. submit → `onSubmitted`; 12. assignee: submit → assignment workflow,
 *       draft → stored as intended owner; 13. recompute.
 */
final class CreateEventOnBehalf
{
    public const NEED_CUSTOMER = 'Choose a customer or enter a new one.';

    public const ASSIGN_FORBIDDEN = 'Assigning an executive needs the “Assign customer care executives” permission.';

    public function __construct(
        private readonly CreateCustomer $createCustomer,
        private readonly DuplicateCustomers $duplicates,
        private readonly CustomerVisibility $customerVisibility,
        private readonly AssignEvents $assign,
        private readonly OnSubmitted $onSubmitted,
        private readonly EventStatusRefresher $status,
    ) {}

    /** @param array<array-key, mixed> $body */
    public function __invoke(array $body, User $actor): Event
    {
        $submit = filter_var($body['submit'] ?? false, FILTER_VALIDATE_BOOL);
        $input = StaffEventInput::parse($body, $submit);

        $assignee = $this->assignee($body['assignedExecutiveId'] ?? null, $actor);

        return DB::transaction(function () use ($body, $input, $submit, $assignee, $actor): Event {
            $customer = $this->customer($body, $input['leadSource']->value, $actor);
            $now = Carbon::now();

            $event = new Event;
            $event->reference = ReferenceNumbers::next('EVT');
            $event->customer_id = $customer->id;
            $event->name = $input['name'];
            $event->category_id = $input['categoryId'];
            $event->date = $input['date'] !== null ? Carbon::parse($input['date']) : null;
            $event->date_flexible = $input['dateFlexible'];
            $event->start_time = $input['startTime'];
            $event->end_time = $input['endTime'];
            $event->guest_count = $input['guestCount'];
            $event->location = $input['location'];
            $event->location_lat = $input['locationLat'];
            $event->location_lng = $input['locationLng'];
            $event->location_place_id = $input['locationPlaceId'];
            $event->venue_name = $input['venueName'];
            $event->setting = $input['setting'];
            $event->description = $input['description'];
            $event->budget_mode = $input['budget']['mode'];
            $event->budget_amount = $input['budget']['amount'];
            $event->budget_min = $input['budget']['min'];
            $event->budget_max = $input['budget']['max'];
            $event->budget_flexible = $input['budget']['flexible'];
            $event->preferences = $input['preferences'];
            $event->lead_source = $input['leadSource'];
            $event->priority = $input['priority'];
            $event->customer_visible_notes = $input['customerVisibleNotes'];
            $event->created_by_staff_id = $actor->id;
            // Drafts keep the intended owner; the assignment workflow runs on submit (step 12).
            $event->assigned_executive_id = ! $submit ? $assignee?->id : null;
            $event->is_draft = ! $submit;
            $event->submitted_at = $submit ? $now : null;
            $event->last_activity_at = $now;
            $event->save();

            foreach ($input['services'] as $i => $s) {
                ServiceRequests::create($event, $s['service'], $s['answers'], $s['notes'], ChangedBy::staff($actor), $i);
            }
            foreach ($input['attachments'] as $a) {
                EventAttachments::link($event->id, $a->id, 'staff', $actor->id);
            }

            CustomerTouch::interacted($customer->id, $submit);

            $source = preg_replace('/_/', ' ', $input['leadSource']->value, 1);
            EventActivity::record(
                $event->id,
                'event',
                $event->id,
                $submit ? 'Event request submitted' : 'Draft event created',
                "Created by {$actor->name} on behalf of {$customer->name} ({$source})",
                ActivityActor::staff($actor),
                internal: false,
            );
            if ($input['internalNote'] !== null) {
                EventActivity::record($event->id, 'note', $event->id, 'Internal note', $input['internalNote'], ActivityActor::staff($actor));
            }

            Audit::record(
                'event.created',
                $event,
                after: ['customer' => $customer->reference, 'onBehalf' => true, 'leadSource' => $input['leadSource']->value, 'draft' => ! $submit],
                entityLabel: $event->reference,
            );

            if ($submit) {
                ($this->onSubmitted)($event, $actor);
            }
            if ($submit && $assignee !== null) {
                $this->assign->assign($event, $assignee, $actor);
            }

            $this->status->refresh($event);

            return $event->refresh();
        });
    }

    private function assignee(mixed $id, User $actor): ?User
    {
        if ($id !== null && $id !== '') {
            $allowed = $actor->hasAnyPermission('events.assign')
                || ($id === $actor->id && $actor->hasAnyPermission('events.view.assigned'));
            if (! $allowed) {
                throw Errors::make(403, self::ASSIGN_FORBIDDEN, ['assignedExecutiveId' => ['Not allowed']]);
            }

            return StaffDirectory::requireActiveInternal($id, 'assignedExecutiveId');
        }

        // A care executive (assigned view only) takes the event, so they can see it.
        if ($actor->hasAnyPermission('events.view.assigned') && ! $actor->hasAnyPermission('events.view.all', 'events.assign')) {
            return $actor;
        }

        return null;
    }

    /** @param array<array-key, mixed> $body */
    private function customer(array $body, string $leadSource, User $actor): Customer
    {
        $customerId = $body['customerId'] ?? null;
        if (is_string($customerId) && $customerId !== '') {
            $customer = Customer::query()->find($customerId);
            if ($customer === null) {
                throw new HttpException(404, CustomerVisibility::NOT_FOUND);
            }
            if ($customer->isMerged()) {
                throw Errors::conflict('This record was merged into another customer.');
            }

            return $customer;
        }

        $new = $body['newCustomer'] ?? null;
        if (! is_array($new)) {
            throw Errors::invalid(['customerId' => ['Required']], self::NEED_CUSTOMER);
        }

        $input = ['name' => $new['name'] ?? null, 'phone' => $new['phone'] ?? null, 'email' => $new['email'] ?? null, 'city' => $new['city'] ?? null, 'leadSource' => $leadSource];
        try {
            $fields = CustomerFields::validateNew($input);
        } catch (HttpResponseException $e) {
            // Re-key the field errors under `newCustomer.` so they do not collide with the event's `name`.
            $response = $e->getResponse();
            $data = $response instanceof JsonResponse ? $response->getData(true) : [];
            $errors = [];
            foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $k => $v) {
                $errors["newCustomer.{$k}"] = array_values((array) $v);
            }
            throw Errors::invalid($errors);
        }

        $existing = $this->duplicates->liveWithPhone($fields['phone']);
        if ($existing !== null) {
            // Decision 8: name the record only when the caller can see it.
            $message = $this->customerVisibility->canSee($existing, $actor)
                ? "A customer with this phone number already exists ({$existing->reference} · {$existing->name}). Select the existing customer instead."
                : DuplicateCustomers::GENERIC_PHONE_DUPLICATE;

            throw Errors::conflict($message, ['phone' => ['Duplicate']]);
        }

        return ($this->createCustomer)([...$input, 'force' => true], $actor);
    }
}
