<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('lists customers with full contact data for holders of customers.contact.view', function () {
    $c = customersMake(['name' => 'Anita Menon', 'phone' => '+919876543210', 'email' => 'anita@example.com']);

    $this->actingAs(staffUser(['operations_manager']), 'staff')
        ->getJson('/api/v1/admin/customers')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0', [
            'id' => $c->id,
            'reference' => $c->reference,
            'name' => 'Anita Menon',
            'phone' => '+919876543210',
            'email' => 'anita@example.com',
            'city' => 'Kochi',
            'leadSource' => 'phone',
            'eventCount' => 0,
            'activeEvents' => 0,
            'bookedValue' => 0,
            'lastInteractionAt' => $c->last_interaction_at->toIso8601ZuluString(),
            'status' => 'lead',
        ]);
});

it('masks the phone and omits the email without customers.contact.view', function () {
    customersMake(['phone' => '+919876543210', 'email' => 'anita@example.com']);

    $row = $this->actingAs(customersStaffWith(['customers.view', 'events.view.all']), 'staff')
        ->getJson('/api/v1/admin/customers')
        ->assertOk()
        ->json('data.0');

    expect($row['phone'])->toBe('•••••• 3210')
        ->and($row)->not->toHaveKey('email');
});

it('needs customers.view', function () {
    $this->actingAs(customersStaffWith(['events.view.all']), 'staff')
        ->getJson('/api/v1/admin/customers')
        ->assertForbidden()
        ->assertJson(['message' => 'You do not have permission to do this.']);
});

it('refuses partner users and guests', function () {
    $this->actingAs(partnerUser(), 'partner')->getJson('/api/v1/admin/customers')->assertStatus(401);
    forgetGuards();
    $this->getJson('/api/v1/admin/customers')->assertUnauthorized();
});

it('hides merged customers unless status=merged is asked for', function () {
    $target = customersMake(['name' => 'Target']);
    customersMake(['name' => 'Gone', 'status' => 'merged', 'merged_into_id' => $target->id]);
    $staff = staffUser();

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers')
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Target');
    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers?status=merged')
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Gone');
});

it('filters by status, executive, lead source and city', function () {
    $exec = staffUser(['customer_care']);
    customersMake(['name' => 'A', 'status' => 'active', 'city' => 'Kochi', 'lead_source' => 'whatsapp', 'assigned_executive_id' => $exec->id]);
    customersMake(['name' => 'B', 'status' => 'lead', 'city' => 'Thrissur', 'lead_source' => 'phone']);
    $staff = staffUser();

    $names = fn (string $q) => collect($this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers?'.$q)->assertOk()->json('data'))->pluck('name')->all();

    expect($names('status=active'))->toBe(['A'])
        ->and($names('executiveId='.$exec->id))->toBe(['A'])
        ->and($names('leadSource=phone'))->toBe(['B'])
        ->and($names('city=THRISSUR'))->toBe(['B'])
        ->and($names('status=&city='))->toHaveCount(2);

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers?status=gone')->assertUnprocessable();
});

it('searches name, reference and city, and contact data only with the permission', function () {
    $a = customersMake(['name' => 'Anita Menon', 'phone' => '+919876543210', 'email' => 'Anita@Example.com', 'city' => 'Kochi']);
    customersMake(['name' => 'Rahul Nair', 'phone' => '+919812345678', 'city' => 'Thrissur']);
    $full = staffUser(['operations_manager']);
    $limited = customersStaffWith(['customers.view', 'events.view.all']);

    $search = fn (User $u, string $s) => collect($this->actingAs($u, 'staff')->getJson('/api/v1/admin/customers?search='.urlencode($s))->assertOk()->json('data'))->pluck('name')->all();

    expect($search($full, 'anita'))->toBe(['Anita Menon'])
        ->and($search($full, strtolower($a->reference)))->toBe(['Anita Menon'])
        ->and($search($full, 'thris'))->toBe(['Rahul Nair'])
        ->and($search($full, '98765 43210'))->toBe(['Anita Menon'])
        ->and($search($full, '3210'))->toBe(['Anita Menon'])
        ->and($search($full, 'anita@example.com'))->toBe(['Anita Menon'])
        ->and($search($full, '50%'))->toBe([])
        ->and($search($limited, '9876543210'))->toBe([])
        ->and($search($limited, '3210'))->toBe([])
        ->and($search($limited, 'anita@example.com'))->toBe([]);
});

it('sorts by last interaction (newest first) by default and by a CustomerRow key on request', function () {
    customersMake(['name' => 'Old', 'last_interaction_at' => Carbon::now()->subDays(3)]);
    customersMake(['name' => 'New', 'last_interaction_at' => Carbon::now()]);
    customersMake(['name' => 'Never', 'last_interaction_at' => null]);
    $staff = staffUser();

    $names = fn (string $q) => collect($this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers?'.$q)->assertOk()->json('data'))->pluck('name')->all();

    expect($names(''))->toBe(['New', 'Old', 'Never'])
        ->and($names('sort=name&dir=asc'))->toBe(['Never', 'New', 'Old'])
        ->and($names('sort=eventCount&dir=desc'))->toHaveCount(3)
        ->and($names('sort=executive'))->toHaveCount(3);

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers?sort=phoneHash')->assertUnprocessable()->assertJsonValidationErrors(['sort']);
});

it('paginates with the M0 meta block', function () {
    foreach (range(1, 3) as $_) {
        customersMake();
    }

    $this->actingAs(staffUser(), 'staff')->getJson('/api/v1/admin/customers?per_page=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta', ['currentPage' => 2, 'perPage' => 2, 'total' => 3, 'lastPage' => 2]);
});

it('limits a user without events.view.all or customers.manage to assigned customers and customers with visible events', function () {
    $exec = customersStaffWith(['customers.view', 'events.view.assigned']);
    $mine = customersMake(['name' => 'Mine', 'assigned_executive_id' => $exec->id]);
    $viaEvent = customersMake(['name' => 'Via event']);
    $other = customersMake(['name' => 'Other']);

    $names = fn () => collect($this->actingAs($exec, 'staff')->getJson('/api/v1/admin/customers')->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

    expect($names())->toBe(['Mine']);
    $this->actingAs($exec, 'staff')->getJson("/api/v1/admin/customers/{$other->id}")->assertNotFound()->assertJson(['message' => 'Customer not found.']);
    $this->actingAs($exec, 'staff')->getJson("/api/v1/admin/customers/{$mine->id}")->assertOk();

    // The Events module rebinds the scope; simulate an event visible to this user.
    app()->instance(CustomerEventScope::class, new class($viaEvent->id) implements CustomerEventScope
    {
        public function __construct(private string $id) {}

        public function customerIdsWithVisibleEvents(User $user): Builder
        {
            return DB::table('customers')->select('id')->where('id', $this->id);
        }
    });

    expect($names())->toBe(['Mine', 'Via event']);
    $this->actingAs($exec, 'staff')->getJson("/api/v1/admin/customers/{$viaEvent->id}")->assertOk();
    $this->actingAs($exec, 'staff')->getJson("/api/v1/admin/customers/{$other->id}")->assertNotFound();
});

it('takes event figures from the CustomerEvents port', function () {
    $c = customersMake();
    app()->bind(CustomerEvents::class, fn () => new class($c->id) implements CustomerEvents
    {
        public function __construct(private string $id) {}

        public function summaries(array $customerIds): array
        {
            return [$this->id => ['eventCount' => 3, 'activeEvents' => 2, 'bookedValue' => 150000]];
        }

        public function orderByMetric(Illuminate\Database\Eloquent\Builder $query, string $metric, string $direction): void {}

        public function eventRows(Customer $customer, User $viewer): array
        {
            return [['id' => 'evt-1', 'reference' => 'EVT-2026-0001']];
        }

        public function activity(Customer $customer, User $viewer, int $limit): array
        {
            return [['id' => 'act-1', 'title' => 'Event request submitted']];
        }

        public function recordCustomerActivity(Customer $customer, string $title, ?string $detail, User $actor): void {}

        public function bookingRows(Customer $customer, User $viewer): array
        {
            return [];
        }

        public function moveToCustomer(Customer $source, Customer $target): array
        {
            return ['events' => 0, 'bookings' => 0, 'payments' => 0, 'tickets' => 0, 'conversations' => 0];
        }
    });
    $staff = staffUser();

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/customers')
        ->assertJsonPath('data.0.eventCount', 3)
        ->assertJsonPath('data.0.activeEvents', 2)
        ->assertJsonPath('data.0.bookedValue', 150000);

    $this->actingAs($staff, 'staff')->getJson("/api/v1/admin/customers/{$c->id}")
        ->assertJsonPath('data.events.0.reference', 'EVT-2026-0001')
        ->assertJsonPath('data.activity.0.title', 'Event request submitted');
});
