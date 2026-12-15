<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Models\Task;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => eventsSeed());

// ------------------------------------------------------------------ create on behalf

it('creates a submitted event on behalf of a customer with every side effect', function () {
    $ops = staffUser(['operations_manager']);
    $customer = customersMake(['status' => CustomerStatus::Lead]);

    $data = $this->actingAs($ops, 'staff')
        ->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, 'internalNote' => 'VIP family']))
        ->assertCreated()
        ->assertJsonPath('data.isDraft', false)
        ->assertJsonPath('data.leadSource', 'phone')
        ->assertJsonPath('data.budget', ['mode' => 'range', 'rangeMin' => 50000000, 'rangeMax' => 80000000, 'flexible' => true])
        ->json('data');

    $event = Event::query()->findOrFail($data['id']);
    expect($event->reference)->toMatch('/^EVT-\d{4}-\d{4}$/')
        ->and($event->status_internal)->toBe(EventStatus::Unassigned)
        ->and($event->status_customer)->toBe('submitted')
        ->and($customer->refresh()->status)->toBe(CustomerStatus::Active);

    $sr = ServiceRequest::query()->where('event_id', $event->id)->sole();
    expect($sr->reference)->toBe("{$event->reference}-S1")
        ->and($sr->schema_version)->toBe(1)
        ->and(RequirementRevision::query()->where('service_request_id', $sr->id)->count())->toBe(1);

    $titles = ActivityEntry::query()->where('event_id', $event->id)->pluck('title')->all();
    expect($titles)->toContain('Event request submitted', 'Internal note');
    $created = ActivityEntry::query()->where('event_id', $event->id)->where('title', 'Event request submitted')->sole();
    expect($created->detail)->toBe("Created by {$ops->name} on behalf of {$customer->name} (phone)")
        ->and($created->internal)->toBeFalse();

    $audit = AuditLog::query()->where('action', 'event.created')->sole();
    expect($audit->after)->toMatchArray(['customer' => $customer->reference, 'onBehalf' => true, 'draft' => false]);
    expect(Task::query()->where('auto_key', "assign:{$event->id}")->value('priority')->value)->toBe('high');
    expect(collect(eventsOutbox('event_request'))->pluck('recipient_id')->all())->not->toContain($ops->id);
});

it('creates the customer from newCustomer and refuses a phone already on file', function () {
    $ops = staffUser(['operations_manager']);
    $input = eventsStaffInput(['newCustomer' => ['name' => 'Meera Nair', 'phone' => '9876512345', 'city' => 'Kochi'], 'submit' => false]);

    $id = $this->actingAs($ops, 'staff')->postJson('/api/v1/admin/events', $input)->assertCreated()->json('data.customerId');
    $existing = Customer::query()->findOrFail($id);
    expect($existing->name)->toBe('Meera Nair');

    $this->postJson('/api/v1/admin/events', $input)
        ->assertStatus(409)
        ->assertJsonPath('message', "A customer with this phone number already exists ({$existing->reference} · Meera Nair). Select the existing customer instead.")
        ->assertJsonPath('errors.phone.0', 'Duplicate');

    $this->postJson('/api/v1/admin/events', eventsStaffInput())
        ->assertStatus(422)
        ->assertJsonPath('message', 'Choose a customer or enter a new one.')
        ->assertJsonPath('errors.customerId.0', 'Required');

    $this->postJson('/api/v1/admin/events', eventsStaffInput(['newCustomer' => ['name' => '', 'phone' => '12', 'city' => 'Kochi']]))
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['newCustomer.name', 'newCustomer.phone']]);
});

it('validates the console input with the console messages', function () {
    $this->actingAs(staffUser(), 'staff');
    $customer = customersMake();

    $this->postJson('/api/v1/admin/events', eventsStaffInput([
        'customerId' => $customer->id, 'name' => ' ', 'categoryId' => 'nope', 'location' => '', 'date' => '2020-01-01', 'guestCount' => 0,
        'services' => [['serviceCategoryId' => 'catering', 'answers' => [], 'notes' => '']],
    ]))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Please correct the highlighted fields.')
        ->assertJsonPath('errors.name.0', 'Event name is required')
        ->assertJsonPath('errors.categoryId.0', 'Choose an event type')
        ->assertJsonPath('errors.location.0', 'Location is required')
        ->assertJsonPath('errors.date.0', 'Event date cannot be in the past')
        ->assertJsonPath('errors.guestCount.0', 'Guest count must be 1–100,000')
        ->assertJson(['errors' => ['catering.mealType' => ['Catering: Meals required is required']]]);

    $this->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, 'services' => []]))
        ->assertStatus(422)->assertJsonPath('errors.services.0', 'Select at least one service');
    $twice = ['serviceCategoryId' => 'catering', 'answers' => eventsCateringAnswers(), 'notes' => ''];
    $this->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, 'services' => [$twice, $twice]]))
        ->assertStatus(422)->assertJsonPath('errors.services.0', 'A service is selected twice');

    // Drafts need only a name and a type.
    $this->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, 'submit' => false, 'location' => '', 'services' => []]))
        ->assertCreated()->assertJsonPath('data.isDraft', true);
});

it('checks who may assign on create, and gives a care executive their own event', function () {
    $care = staffUser(['customer_care']);
    $other = staffUser(['customer_care']);
    $customer = customersMake();

    $this->actingAs($care, 'staff')
        ->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id, 'assignedExecutiveId' => $other->id]))
        ->assertStatus(403)
        ->assertJsonPath('errors.assignedExecutiveId.0', 'Not allowed');

    $id = $this->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => $customer->id]))
        ->assertCreated()->assertJsonPath('data.assignedExecutiveId', $care->id)->json('data.id');

    $this->getJson("/api/v1/admin/events/{$id}")->assertOk()->assertJsonPath('data.status', 'underReview');
    expect(Task::query()->where('auto_key', "verify:{$id}")->value('assignee_id'))->toBe($care->id)
        ->and($customer->refresh()->assigned_executive_id)->toBe($care->id)
        ->and(eventsOutbox('careAssigned'))->toHaveCount(1);
});

it('keeps the intended owner of a staff draft and assigns on submit', function () {
    $ops = staffUser(['operations_manager']);
    $exec = staffUser(['customer_care']);
    $event = eventsCreate(['submit' => false, 'assignedExecutiveId' => $exec->id], $ops);

    expect($event->status_internal)->toBe(EventStatus::Draft)
        ->and($event->assigned_executive_id)->toBe($exec->id)
        ->and(Task::query()->count())->toBe(0);

    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$event->id}/submit")
        ->assertOk()->assertJsonPath('data.isDraft', false)->assertJsonPath('data.assignedExecutiveId', $exec->id);
    expect($event->refresh()->status_internal)->toBe(EventStatus::UnderReview)
        ->and(Task::query()->where('auto_key', "assign:{$event->id}")->value('status'))->toBe(TaskStatus::Done)
        ->and(Task::query()->where('auto_key', "verify:{$event->id}")->value('status'))->toBe(TaskStatus::Open);

    $this->postJson("/api/v1/admin/events/{$event->id}/submit")->assertStatus(409)->assertJsonPath('message', 'This event was already submitted.');
});

// ------------------------------------------------------------------ visibility

it('hides events outside the caller scope with 404', function () {
    $event = eventsCreate();
    $care = staffUser(['customer_care']);

    $this->actingAs($care, 'staff')->getJson("/api/v1/admin/events/{$event->id}")->assertNotFound()->assertJsonPath('message', 'Event not found.');
    $this->getJson('/api/v1/admin/events')->assertOk()->assertJsonPath('meta.total', 0);
    $this->postJson("/api/v1/admin/events/{$event->id}/escalate", ['reason' => 'x'])->assertNotFound();
    forgetGuards();

    $this->actingAs(customersStaffWith(['customers.view']), 'staff')->getJson("/api/v1/admin/events/{$event->id}")->assertNotFound();
    forgetGuards();
    $this->actingAs(staffUser(['partner_relations']), 'staff')->getJson("/api/v1/admin/events/{$event->id}")->assertOk();
});

// ------------------------------------------------------------------ edit

it('edits with a required version, audits the changes and revises service requests on material changes', function () {
    $ops = staffUser(['operations_manager']);
    $event = eventsCreate([], $ops);
    $this->actingAs($ops, 'staff');

    $this->patchJson("/api/v1/admin/events/{$event->id}", ['guestCount' => 300])->assertStatus(428);
    $this->patchJson("/api/v1/admin/events/{$event->id}", ['guestCount' => 300], ['If-Unmodified-Since-Version' => '999'])->assertStatus(409);

    $data = $this->patchJson("/api/v1/admin/events/{$event->id}", ['guestCount' => 300, 'name' => 'Renamed', 'reason' => 'Customer called'], ['If-Unmodified-Since-Version' => (string) $event->version])
        ->assertOk()
        ->assertJsonPath('data.guestCount', 300)
        ->assertJsonPath('data.version', $event->version + 1)
        ->json('data');

    $audit = AuditLog::query()->where('action', 'event.updated')->sole();
    expect($audit->before)->toEqual(['guestCount' => 250, 'name' => 'Asha & Rahul wedding'])
        ->and($audit->reason)->toBe('Customer called');
    $sr = ServiceRequest::query()->where('event_id', $event->id)->sole();
    $rev = RequirementRevision::query()->where('service_request_id', $sr->id)->orderByDesc('version')->first();
    expect($rev?->material)->toBeTrue()->and($rev?->version)->toBe(2);

    // Nothing changed: same version, no new audit.
    $this->patchJson("/api/v1/admin/events/{$event->id}", ['guestCount' => 300], ['If-Unmodified-Since-Version' => (string) $data['version']])
        ->assertOk()->assertJsonPath('data.version', $data['version']);
    expect(AuditLog::query()->where('action', 'event.updated')->count())->toBe(1);

    $this->patchJson("/api/v1/admin/events/{$event->id}", ['date' => '2020-01-01'], ['If-Unmodified-Since-Version' => (string) $data['version']])
        ->assertStatus(422)->assertJsonPath('message', 'Event date cannot be in the past.');

    // Decision 13: app-only fields are editable too.
    $this->patchJson("/api/v1/admin/events/{$event->id}", ['venueKind' => 'needSuggestions', 'needsServiceHelp' => true], ['If-Unmodified-Since-Version' => (string) $data['version']])
        ->assertOk()->assertJsonPath('data.needsServiceHelp', true);
});

// ------------------------------------------------------------------ assign / verify / clarification

it('assigns in bulk, records the workflow and refuses closed events', function () {
    $ops = staffUser(['operations_manager']);
    $a = eventsCreate([], $ops);
    $b = eventsCreate([], $ops);
    $exec = staffUser(['customer_care']);
    $this->actingAs($ops, 'staff');

    $this->postJson('/api/v1/admin/events/assign', ['eventIds' => [$a->id, $b->id], 'executiveId' => partnerUser()->id])
        ->assertStatus(422)->assertJsonPath('message', 'Choose an active internal user.');
    $this->postJson('/api/v1/admin/events/assign', ['eventIds' => [$a->id, $b->id], 'executiveId' => $exec->id])->assertNoContent();

    expect(Event::query()->whereIn('id', [$a->id, $b->id])->pluck('assigned_executive_id')->unique()->values()->all())->toBe([$exec->id])
        ->and(collect(eventsOutbox('assignment'))->pluck('recipient_id')->unique()->values()->all())->toBe([$exec->id])
        ->and(AuditLog::query()->where('action', 'event.assigned')->count())->toBe(2);
    $audit = AuditLog::query()->where('action', 'event.assigned')->where('entity_id', $a->id)->sole();
    expect($audit->before)->toBe(['executive' => '—']);

    // Reassigning moves the open automatic tasks.
    $exec2 = staffUser(['customer_care']);
    $this->postJson('/api/v1/admin/events/assign', ['eventIds' => [$a->id], 'executiveId' => $exec2->id])->assertNoContent();
    expect(Task::query()->where('auto_key', "verify:{$a->id}")->value('assignee_id'))->toBe($exec2->id);

    $this->postJson("/api/v1/admin/events/{$b->id}/cancel", ['reason' => 'Postponed'])->assertNoContent();
    $this->postJson('/api/v1/admin/events/assign', ['eventIds' => [$b->id], 'executiveId' => $exec2->id])
        ->assertStatus(409)->assertJsonPath('message', 'Closed or cancelled events cannot be reassigned.');

    forgetGuards();
    $this->actingAs($exec, 'staff')->postJson('/api/v1/admin/events/assign', ['eventIds' => [$a->id], 'executiveId' => $exec->id])->assertForbidden();
});

it('verifies requirements once and opens quotation tasks', function () {
    $ops = staffUser(['operations_manager']);
    $event = eventsCreate(['assignedExecutiveId' => $ops->id], $ops);
    $this->actingAs($ops, 'staff');

    $this->postJson("/api/v1/admin/events/{$event->id}/verify-requirements")->assertNoContent();
    $this->postJson("/api/v1/admin/events/{$event->id}/verify-requirements")->assertNoContent();

    $sr = ServiceRequest::query()->where('event_id', $event->id)->sole();
    expect(AuditLog::query()->where('action', 'event.requirements_verified')->count())->toBe(1)
        ->and(Task::query()->where('auto_key', "verify:{$event->id}")->value('status'))->toBe(TaskStatus::Done)
        ->and(Task::query()->where('auto_key', "request-quotes:{$sr->id}")->value('title'))->toBe('Request quotations: Catering');

    $draft = eventsCreate(['submit' => false], $ops);
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$draft->id}/verify-requirements")->assertStatus(409);
});

it('opens and resolves clarifications on the event or a service request', function () {
    $ops = staffUser(['operations_manager']);
    $event = eventsCreate(['assignedExecutiveId' => $ops->id], $ops);
    $sr = ServiceRequest::query()->where('event_id', $event->id)->sole();
    $this->actingAs($ops, 'staff');

    $this->postJson("/api/v1/admin/events/{$event->id}/clarification", ['serviceRequestId' => null, 'open' => true, 'message' => ''])->assertStatus(422);
    $this->postJson("/api/v1/admin/events/{$event->id}/clarification", ['serviceRequestId' => '01J00000000000000000000000', 'open' => true, 'message' => 'Which hall?'])
        ->assertNotFound()->assertJsonPath('message', 'Service request not found.');

    $this->postJson("/api/v1/admin/events/{$event->id}/clarification", ['serviceRequestId' => $sr->id, 'open' => true, 'message' => 'Veg only?'])->assertNoContent();
    expect($event->refresh()->status_internal)->toBe(EventStatus::ClarificationRequired)
        ->and($sr->refresh()->status_customer)->toBe('clarification_required')
        ->and(Task::query()->where('auto_key', "clarify:{$sr->id}")->value('title'))->toBe('Get clarification from customer (Catering)')
        ->and(eventsOutbox('clarificationRequested'))->toHaveCount(1);

    $this->postJson("/api/v1/admin/events/{$event->id}/clarification", ['serviceRequestId' => $sr->id, 'open' => false, 'message' => 'Answered'])->assertNoContent();
    expect($event->refresh()->status_internal)->toBe(EventStatus::UnderReview)
        ->and(Task::query()->where('auto_key', "clarify:{$sr->id}")->value('status'))->toBe(TaskStatus::Done)
        ->and(ActivityEntry::query()->where('title', 'Clarification resolved (Catering)')->sole()->internal)->toBeFalse();
});

// ------------------------------------------------------------------ notes / attachments / escalate / cancel / close

it('adds notes and attachments and escalates', function () {
    catalogFakeStorage();
    $ops = staffUser(['operations_manager']);
    $manager = staffUser(['operations_manager']);
    $event = eventsCreate([], $ops);
    $this->actingAs($ops, 'staff');

    $this->postJson("/api/v1/admin/events/{$event->id}/notes", ['text' => ' '])->assertStatus(422)->assertJsonPath('message', 'Note cannot be empty.');
    $this->postJson("/api/v1/admin/events/{$event->id}/notes", ['text' => 'Called back'])->assertNoContent();

    $file = catalogUploadImage($ops, 'event_document', 'internal');
    $this->actingAs($ops, 'staff');
    $this->postJson("/api/v1/admin/events/{$event->id}/attachments", ['id' => $file->id])->assertNoContent();
    $this->postJson("/api/v1/admin/events/{$event->id}/attachments", ['id' => $file->id])->assertNoContent();
    $this->postJson("/api/v1/admin/events/{$event->id}/attachments", ['id' => 'missing'])->assertStatus(422);
    $this->getJson("/api/v1/admin/events/{$event->id}")->assertOk()->assertJsonCount(1, 'data.event.attachments')
        ->assertJsonPath('data.event.attachments.0.url', "/api/v1/admin/files/{$file->id}");
    expect(ActivityEntry::query()->where('subject_type', 'document')->sole()->internal)->toBeTrue();

    $this->postJson("/api/v1/admin/events/{$event->id}/escalate", ['reason' => ''])
        ->assertStatus(422)->assertJsonPath('message', 'Explain why this event needs escalation.');
    $this->postJson("/api/v1/admin/events/{$event->id}/escalate", ['reason' => 'Customer upset'])->assertNoContent();
    expect($event->refresh()->priority->value)->toBe('urgent')
        ->and(Task::query()->where('auto_key', "escalation:{$event->id}")->value('priority')->value)->toBe('urgent')
        ->and(collect(eventsOutbox('support_escalation'))->pluck('recipient_id')->all())->toBe([$manager->id]);

    forgetGuards();
    $viewer = customersStaffWith(['events.view.all']);
    $this->actingAs($viewer, 'staff')->postJson("/api/v1/admin/events/{$event->id}/notes", ['text' => 'x'])
        ->assertForbidden()->assertJsonPath('message', 'You do not have permission to add notes to this event.');
});

it('cancels and closes events with their side effects', function () {
    $ops = staffUser(['operations_manager']);
    $event = eventsCreate([], $ops);
    $this->actingAs($ops, 'staff');

    $this->postJson("/api/v1/admin/events/{$event->id}/cancel", ['reason' => ''])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $this->postJson("/api/v1/admin/events/{$event->id}/cancel", ['reason' => 'Customer postponed'])->assertNoContent();
    $event->refresh();
    expect($event->status_internal)->toBe(EventStatus::Cancelled)
        ->and($event->cancelled_by)->toBe('staff')
        ->and(Task::query()->where('event_id', $event->id)->whereIn('status', ['open', 'in_progress'])->count())->toBe(0)
        ->and(eventsOutbox('supportUpdate'))->toHaveCount(1);
    $this->postJson("/api/v1/admin/events/{$event->id}/cancel", ['reason' => 'Again'])->assertStatus(409);
    $this->patchJson("/api/v1/admin/events/{$event->id}", ['name' => 'x'], ['If-Unmodified-Since-Version' => (string) $event->version])
        ->assertStatus(409)->assertJsonPath('message', 'Closed or cancelled events cannot be edited.');

    $other = eventsCreate([], $ops);
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$other->id}/close")->assertNoContent();
    expect($other->refresh()->status_internal)->toBe(EventStatus::Completed)
        ->and(AuditLog::query()->where('action', 'event.closed')->count())->toBe(1);
});

// ------------------------------------------------------------------ service requests

it('adds, revises and cancels services', function () {
    $ops = staffUser(['operations_manager']);
    $event = eventsCreate([], $ops);
    $this->actingAs($ops, 'staff');

    $this->postJson("/api/v1/admin/events/{$event->id}/services", ['serviceCategoryId' => 'catering', 'answers' => [], 'notes' => ''])
        ->assertStatus(409)->assertJsonPath('message', 'Catering is already part of this event.');
    $view = $this->postJson("/api/v1/admin/events/{$event->id}/services", ['serviceCategoryId' => 'decoration', 'answers' => ['theme' => 'Royal'], 'notes' => 'Gold'])
        ->assertCreated()
        ->assertJsonPath('data.reference', "{$event->reference}-S2")
        ->assertJsonPath('data.categoryName', 'Stage and decoration')
        ->assertJsonPath('data.status', 'pendingReview')
        ->json('data');

    $this->putJson("/api/v1/admin/service-requests/{$view['id']}/requirements", ['answers' => ['theme' => 'Minimal modern'], 'notes' => '', 'reason' => ''])
        ->assertStatus(422)->assertJsonPath('message', 'Explain what changed.');
    $this->putJson("/api/v1/admin/service-requests/{$view['id']}/requirements", ['answers' => ['theme' => 'Minimal modern'], 'notes' => '', 'reason' => 'Changed mind', 'material' => true])
        ->assertNoContent();
    expect(ServiceRequest::query()->findOrFail($view['id'])->answers)->toBe(['theme' => 'Minimal modern'])
        ->and(AuditLog::query()->where('action', 'service_request.requirements_changed')->sole()->before)->toBe(['theme' => 'Royal']);
    $this->putJson('/api/v1/admin/service-requests/01J00000000000000000000000/requirements', ['reason' => 'x'])
        ->assertNotFound()->assertJsonPath('message', 'Service request not found.');

    $this->postJson("/api/v1/admin/service-requests/{$view['id']}/cancel", ['reason' => 'Not needed'])->assertNoContent();
    $this->postJson("/api/v1/admin/service-requests/{$view['id']}/cancel", ['reason' => 'Not needed'])->assertStatus(409);
    $this->putJson("/api/v1/admin/service-requests/{$view['id']}/requirements", ['answers' => [], 'reason' => 'x'])
        ->assertStatus(409)->assertJsonPath('message', 'This service was cancelled.');

    // A cancelled service may be added again; the reference counts cancelled ones.
    $this->postJson("/api/v1/admin/events/{$event->id}/services", ['serviceCategoryId' => 'decoration'])
        ->assertCreated()->assertJsonPath('data.reference', "{$event->reference}-S3");

    $rows = $this->getJson('/api/v1/admin/service-requests?status[]=pendingReview')->assertOk()->json('data');
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toHaveKeys(['eventReference', 'eventName', 'eventDate', 'overdueInvitations']);
});

// ------------------------------------------------------------------ list / export / saved filters

it('filters, sorts and exports the event list', function () {
    $ops = staffUser(['operations_manager']);
    $a = eventsCreate(['name' => 'Alpha party', 'location' => 'Kochi'], $ops);
    eventsCreate(['name' => 'Beta =cmd', 'location' => 'Trivandrum', 'priority' => 'urgent'], $ops, customersMake(['name' => '=HYPERLINK(1)']));
    eventsCreate(['name' => 'Gamma draft', 'submit' => false], $ops);
    $this->actingAs($ops, 'staff');

    $names = fn (string $q) => collect($this->getJson("/api/v1/admin/events?{$q}")->assertOk()->json('data'))->pluck('name')->all();
    expect($names('scope=requests&sort=name&dir=asc'))->toBe(['Alpha party', 'Beta =cmd', 'Gamma draft'])
        ->and($names('location=trivand'))->toBe(['Beta =cmd'])
        ->and($names('search=alpha'))->toBe(['Alpha party'])
        ->and($names('unassigned=true&sort=name&dir=asc'))->toBe(['Alpha party', 'Beta =cmd'])
        ->and($names('attention=true&sort=name&dir=asc'))->toBe(['Alpha party', 'Beta =cmd'])
        ->and($names('priority[]=urgent'))->toBe(['Beta =cmd'])
        ->and($names('status[]=draft'))->toBe(['Gamma draft'])
        ->and($names("customerId={$a->customer_id}"))->toBe(['Alpha party']);

    $csv = $this->get('/api/v1/admin/events/export?sort=name&dir=asc')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
    $lines = explode("\r\n", (string) $csv);
    expect($lines[0])->toBe('Reference,Event,Type,Customer,Date,Location,Guests,Services,Budget,Executive,Status,Next action,Priority,Created')
        ->and($lines)->toHaveCount(4)
        ->and($lines[2])->toContain(",'=HYPERLINK(1),")
        ->and($lines[1])->toContain('₹5L–₹8L');
    expect(AuditLog::query()->where('action', 'events.exported')->sole()->entity_label)->toBe('3 rows');

    forgetGuards();
    $this->actingAs(staffUser(['customer_care']), 'staff')->get('/api/v1/admin/events/export')->assertForbidden();
});

it('saves, lists and deletes own filters only', function () {
    $me = staffUser(['customer_care']);
    $other = staffUser(['customer_care']);
    $this->actingAs($me, 'staff');

    $this->postJson('/api/v1/admin/saved-filters', ['screen' => 'events', 'name' => ' ', 'params' => []])
        ->assertStatus(422)->assertJsonPath('message', 'Name the filter.');
    $id = $this->postJson('/api/v1/admin/saved-filters', ['screen' => 'events', 'name' => 'Urgent', 'params' => ['priority' => 'urgent']])
        ->assertCreated()->assertJsonPath('data.params', ['priority' => 'urgent'])->json('data.id');
    $this->getJson('/api/v1/admin/saved-filters?screen=events')->assertOk()->assertJsonCount(1, 'data');
    forgetGuards();

    $this->actingAs($other, 'staff')->getJson('/api/v1/admin/saved-filters')->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson("/api/v1/admin/saved-filters/{$id}")->assertNoContent();
    expect(DB::table('saved_filters')->count())->toBe(1);
    forgetGuards();

    $this->actingAs($me, 'staff')->deleteJson("/api/v1/admin/saved-filters/{$id}")->assertNoContent();
    expect(DB::table('saved_filters')->count())->toBe(0);
});
