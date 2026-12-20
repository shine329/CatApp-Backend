<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Actions\AddCustomerNote;
use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

function customersMergeAs(User $user, Customer $target, array $body)
{
    return test()->actingAs($user, 'staff')->postJson("/api/v1/admin/customers/{$target->id}/merge", $body);
}

it('merges a source into the target', function () {
    $staff = staffUser();
    $target = customersMake(['name' => 'Anita Menon', 'preferences' => ['Vegetarian']]);
    $source = customersMake(['name' => 'Anita M', 'phone' => '+919812345678', 'email' => 'anita@example.com', 'preferences' => ['Outdoor', 'Vegetarian']]);
    AddCustomerNote::write($source, 'Called twice', $staff, now()->subDay());

    $spy = new stdClass;
    $spy->moved = null;
    app()->bind(CustomerEvents::class, fn () => new class($spy) implements CustomerEvents
    {
        public function __construct(private stdClass $spy) {}

        public function summaries(array $customerIds): array
        {
            return [];
        }

        public function orderByMetric(Builder $query, string $metric, string $direction): void {}

        public function eventRows(Customer $customer, User $viewer): array
        {
            return [];
        }

        public function activity(Customer $customer, User $viewer, int $limit): array
        {
            return [];
        }

        public function recordCustomerActivity(Customer $customer, string $title, ?string $detail, User $actor): void {}

        public function bookingRows(Customer $customer, User $viewer): array
        {
            return [];
        }

        public function moveToCustomer(Customer $source, Customer $target): array
        {
            $this->spy->moved = [$source->id, $target->id];

            return ['events' => 2, 'bookings' => 0, 'payments' => 0, 'tickets' => 0, 'conversations' => 0];
        }
    });

    $data = customersMergeAs($staff, $target, ['sourceId' => $source->id, 'reason' => 'Same person'])
        ->assertOk()
        ->json('data');

    expect($spy->moved)->toBe([$source->id, $target->id])
        ->and($data['id'])->toBe($target->id)
        ->and($data['preferences'])->toBe(['Vegetarian', 'Outdoor'])
        ->and($data['email'])->toBe('anita@example.com')
        ->and($data['version'])->toBe(2)
        ->and(collect($data['internalNotes'])->pluck('text')->all())->toBe([
            "Merged {$source->reference} (Anita M, •••••• 5678) into this record: Same person",
            'Called twice',
        ]);

    $source->refresh();
    expect($source->status->value)->toBe('merged')
        ->and($source->merged_into_id)->toBe($target->id);

    $log = AuditLog::query()->where('action', 'customer.merged')->sole();
    expect($log->entity_id)->toBe($target->id)
        ->and($log->before)->toBe(['source' => $source->reference])
        ->and($log->after)->toEqual(['events' => 2, 'bookings' => 0, 'payments' => 0, 'tickets' => 0, 'conversations' => 0])
        ->and($log->reason)->toBe('Same person');

    // The source's phone is free again.
    test()->actingAs($staff, 'staff')->postJson('/api/v1/admin/customers', [
        'name' => 'New Person', 'phone' => '9812345678', 'city' => 'Kochi', 'leadSource' => 'phone',
    ])->assertCreated();
});

it('moves the app account to the target when only the source is linked', function () {
    $session = customerSignIn('9812345678');
    $target = customersMake(['name' => 'Target']);
    $source = customersMake(['name' => 'Source', 'phone' => '+919812345678', 'account_id' => $session['customer']['id']]);

    customersMergeAs(staffUser(), $target, ['sourceId' => $source->id, 'reason' => 'Duplicate'])
        ->assertOk()
        ->assertJsonPath('data.appLinked', true);

    expect($target->refresh()->account_id)->toBe($session['customer']['id'])
        ->and($source->refresh()->account_id)->toBeNull();
});

it('refuses invalid merges', function () {
    $staff = staffUser();
    $a = customersMake();
    $b = customersMake();
    $merged = customersMake(['status' => 'merged', 'merged_into_id' => $a->id]);

    customersMergeAs($staff, $a, ['sourceId' => $a->id, 'reason' => 'x'])
        ->assertUnprocessable()->assertJson(['message' => 'Choose two different customers.']);
    customersMergeAs($staff, $a, ['sourceId' => $b->id, 'reason' => '  '])
        ->assertUnprocessable()->assertJson(['message' => 'A reason is required.']);
    customersMergeAs($staff, $a, ['sourceId' => $merged->id, 'reason' => 'x'])
        ->assertConflict()->assertExactJson(['message' => 'One of these records was already merged.']);
    customersMergeAs($staff, $a, ['sourceId' => '01JUNKNOWN0000000000000000', 'reason' => 'x'])
        ->assertNotFound();

    customersMergeAs(customersStaffWith(['customers.view', 'customers.manage']), $a, ['sourceId' => $b->id, 'reason' => 'x'])
        ->assertForbidden();
});

it('refuses to merge a record twice', function () {
    $staff = staffUser();
    $a = customersMake();
    $b = customersMake();

    customersMergeAs($staff, $a, ['sourceId' => $b->id, 'reason' => 'dup'])->assertOk();
    customersMergeAs($staff, $a, ['sourceId' => $b->id, 'reason' => 'dup'])
        ->assertConflict()->assertJson(['message' => 'One of these records was already merged.']);
    customersMergeAs($staff, $b, ['sourceId' => $a->id, 'reason' => 'dup'])->assertConflict();
});

it('refuses to merge two app-linked customers (decision 9)', function () {
    $one = customerSignIn('9812345678');
    $this->travel(31)->seconds();
    $two = customerSignIn('9898989898');
    $a = customersMake(['phone' => '+919812345678', 'account_id' => $one['customer']['id']]);
    $b = customersMake(['phone' => '+919898989898', 'account_id' => $two['customer']['id']]);

    customersMergeAs(staffUser(), $a, ['sourceId' => $b->id, 'reason' => 'dup'])
        ->assertConflict()
        ->assertExactJson(['message' => 'Both customers use the mobile app. Merge is not supported.']);

    expect($b->refresh()->status->value)->toBe('lead')
        ->and(CustomerAccount::query()->count())->toBe(2);
});
