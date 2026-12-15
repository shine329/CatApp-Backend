<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Events\Integration\EventsCustomerEvents;
use App\Modules\Events\Integration\EventsCustomerEventScope;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;

/* The Events implementations of the Customers ports (spec § 1.6, § 4.3). */

beforeEach(fn () => eventsSeed());

it('binds the Events implementations of the Customers ports', function () {
    expect(app(CustomerEvents::class))->toBeInstanceOf(EventsCustomerEvents::class)
        ->and(app(CustomerEventScope::class))->toBeInstanceOf(EventsCustomerEventScope::class);
});

it('shows real event counts in the customer list and detail', function () {
    $ops = staffUser(['operations_manager']);
    $busy = customersMake(['name' => 'Busy customer']);
    $quiet = customersMake(['name' => 'Quiet customer']);
    eventsCreate([], $ops, $busy);
    eventsCreate(['submit' => false], $ops, $busy);
    $cancelled = eventsCreate([], $ops, $busy);
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/events/{$cancelled->id}/cancel", ['reason' => 'No longer needed'])->assertNoContent();

    // A customer-created draft is not counted (decision 1).
    $s = customerSignIn(substr($quiet->phone_e164, 3));
    eventsApp($s['token'], 'POST', '/events', ['categoryId' => 'wedding'])->assertCreated();

    $rows = collect($this->actingAs($ops, 'staff')->getJson('/api/v1/admin/customers?sort=eventCount&dir=desc')->assertOk()->json('data'))->keyBy('name');
    expect($rows['Busy customer'])->toMatchArray(['eventCount' => 3, 'activeEvents' => 1, 'bookedValue' => 0])
        ->and($rows['Quiet customer'])->toMatchArray(['eventCount' => 0, 'activeEvents' => 0])
        ->and($rows->keys()->first())->toBe('Busy customer');

    $detail = $this->getJson("/api/v1/admin/customers/{$busy->id}")->assertOk()->json('data');
    expect(json_encode($detail))->toContain($cancelled->reference);
});

it('lets a care executive see customers of the events assigned to them', function () {
    $ops = staffUser(['operations_manager']);
    // customers.manage sees every customer; a viewer with assigned events only sees theirs (§ 1.6).
    $care = customersStaffWith(['customers.view', 'events.view.assigned']);
    $mine = customersMake(['name' => 'Mine']);
    $theirs = customersMake(['name' => 'Theirs']);
    eventsCreate(['assignedExecutiveId' => $care->id], $ops, $mine);
    eventsCreate([], $ops, $theirs);

    $names = collect($this->actingAs($care, 'staff')->getJson('/api/v1/admin/customers')->assertOk()->json('data'))->pluck('name')->all();
    expect($names)->toContain('Mine')->not->toContain('Theirs');
});

it('moves events to the target on a customer merge', function () {
    $ops = staffUser(['super_admin']);
    $target = customersMake(['name' => 'Target']);
    $source = customersMake(['name' => 'Source']);
    $a = eventsCreate([], $ops, $source);
    $b = eventsCreate(['submit' => false], $ops, $source);

    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/customers/{$target->id}/merge", ['sourceId' => $source->id, 'reason' => 'Same person'])->assertOk();

    expect(Event::query()->whereIn('id', [$a->id, $b->id])->pluck('customer_id')->unique()->values()->all())->toBe([$target->id])
        ->and(Event::query()->findOrFail($a->id)->version)->toBe($a->version + 1);
    $row = collect($this->getJson('/api/v1/admin/customers')->json('data'))->firstWhere('id', $target->id);
    expect($row['eventCount'])->toBe(2);
});

it('records customer notes as customer activity', function () {
    $ops = staffUser(['operations_manager']);
    $customer = customersMake();
    $this->actingAs($ops, 'staff')->postJson("/api/v1/admin/customers/{$customer->id}/notes", ['text' => 'Prefers WhatsApp'])->assertSuccessful();

    $entry = ActivityEntry::query()->where('subject_type', 'customer')->where('subject_id', $customer->id)->first();
    expect($entry?->event_id)->toBeNull()
        ->and($entry?->internal)->toBeTrue();
});
