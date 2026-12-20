<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingTransitions;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Actions\DecisionInput;
use App\Modules\Proposals\Actions\RecordCustomerDecision;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Quotations\Models\Quotation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * M3 (Bookings) test helpers, shared by WP0 and WP-A/B/C. Prefix `bookings*`.
 *
 * `bookingsAccepted()` builds the M2 chain with the model factories of
 * SourcingHelpers.php (`sourcingScenario`) and then accepts the proposal
 * through the REAL `RecordCustomerDecision` action, so bookings, their
 * `created` revisions, `confirm-booking:{bookingId}` tasks, activity, audit
 * and outbox rows exist exactly as in production.
 *
 * Golden figures (defaults, see SourcingHelpers.php): one booking per
 * service, agreed 10,584,000, partner payable 9,450,000, margin 1,134,000
 * (12 %); with the `line-N:o1` extra +118,000 on both amounts.
 */

/** An operations manager (bookings.view/confirm/manage, events.view.all, internal.finance.view, customers.contact.view). */
function bookingsOps(string $name = 'Omar Operations'): User
{
    $user = staffUser(['operations_manager']);
    $user->forceFill(['name' => $name])->save();

    return $user->refresh();
}

/**
 * A published proposal accepted through `RecordCustomerDecision`.
 *
 * Options: `app` (true → the customer accepts in the app, else staff record it
 * as `ops` by phone), `lineIds` (default every line), `optionalIds`
 * (e.g. `['line-1:o1']`), `date` / `location` / `executive` / `customer`
 * (passed to the event factory).
 *
 * @param  list<string>  $services
 * @param  array{app?: bool, lineIds?: list<string>, optionalIds?: list<string>, date?: string, location?: string, executive?: User, customer?: Customer}  $options
 * @return array{event: Event, customer: Customer, executive: User, ops: User, partners: array<string, ServicePartner>, quotations: array<string, Quotation>, proposal: Proposal, decision: CustomerDecision, bookings: array<string, Booking>, token: string|null}
 */
function bookingsAccepted(array $services = ['catering'], array $options = []): array
{
    $app = ($options['app'] ?? false) ? sourcingAppCustomer() : null;
    $eventOptions = array_intersect_key($options, array_flip(['date', 'location', 'executive', 'customer']));
    if ($app !== null) {
        $eventOptions['customer'] = $app['customer'];
    }
    $s = sourcingScenario($services, true, $eventOptions);
    $ops = bookingsOps();
    /** @var Proposal $proposal */
    $proposal = $s['proposal'];
    $customer = Customer::query()->findOrFail($s['event']->customer_id);

    $lineIds = $options['lineIds'] ?? [];
    $optionalIds = $options['optionalIds'] ?? [];
    $kind = $lineIds === [] ? DecisionKind::Accepted : DecisionKind::PartiallyAccepted;
    $input = $app !== null
        ? DecisionInput::app($kind, 'pkg-1', $lineIds, $optionalIds, null, CustomerAccount::query()->findOrFail($app['accountId']), $customer, null)
        : DecisionInput::staff($kind, 'pkg-1', $lineIds, $optionalIds, null, 'phone', $ops, null);
    $decision = app(RecordCustomerDecision::class)($proposal->id, $input);

    $bookings = [];
    foreach (Booking::query()->where('decision_id', $decision->id)->orderBy('reference')->get() as $b) {
        $bookings[$b->service_category_id] = $b;
    }

    return [
        'event' => sourcingRefresh($s['event']),
        'customer' => $customer->refresh(),
        'executive' => $s['executive'],
        'ops' => $ops,
        'partners' => $s['partners'],
        'quotations' => $s['quotations'],
        'proposal' => $proposal->refresh(),
        'decision' => $decision,
        'bookings' => $bookings,
        'token' => $app['token'] ?? null,
    ];
}

/**
 * Forces a booking into `$status` for a test (no state machine, no revision,
 * audit, task or outbox rows), with the fields that status implies:
 * partner reconfirmed for confirmed-like statuses, `confirmed_at`,
 * `completed_at`, `cancelled_at`, `status_before_cancellation` (confirmed)
 * for `cancellation_requested`, a dispute reason for `disputed`. Recomputes
 * the event's derived statuses. Returns the fresh booking.
 */
function bookingsAt(Booking $booking, BookingStatus $status): Booking
{
    $now = Carbon::now();
    $fill = ['status' => $status];
    if (! $status->isPending()) {
        $fill['partner_reconfirmed'] = true;
        $fill['partner_confirmed_at'] = $booking->partner_confirmed_at ?? $now;
    }
    if (! $status->isPending() && $status !== BookingStatus::Cancelled) {
        $fill['confirmed_at'] = $booking->confirmed_at ?? $now;
    }
    if ($status === BookingStatus::Completed) {
        $fill['completed_at'] = $now;
    }
    if ($status === BookingStatus::Cancelled) {
        $fill['cancelled_at'] = $now;
        $fill['cancellation_reason'] = $booking->cancellation_reason ?? 'catapp: test';
    }
    if ($status === BookingStatus::CancellationRequested) {
        $fill['status_before_cancellation'] = BookingStatus::Confirmed;
        $fill['cancellation_reason'] = $booking->cancellation_reason ?? 'customer: test';
    }
    if ($status === BookingStatus::Disputed) {
        $fill['dispute_reason'] = $booking->dispute_reason ?? 'Test dispute';
    }
    $booking->forceFill($fill)->save();
    BookingTransitions::refreshEvent($booking);

    return $booking->refresh();
}

/** Sends a staff `/admin` request as `$user` (guards reset first). */
function bookingsAdmin(User $user, string $method, string $uri, array $data = [], array $headers = []): TestResponse
{
    forgetGuards();

    return test()->actingAs($user, 'staff')->json($method, '/api/v1/admin'.$uri, $data, $headers);
}

/** `If-Unmodified-Since-Version` for the booking's current version (+ a fresh Idempotency-Key). */
function bookingsVersion(Booking $booking): array
{
    return ['If-Unmodified-Since-Version' => (string) $booking->refresh()->version, 'Idempotency-Key' => (string) Str::uuid()];
}

/** An open automatic task by key, or null. */
function bookingsTask(string $autoKey): ?object
{
    return DB::table('tasks')->where('auto_key', $autoKey)->whereIn('status', ['open', 'in_progress'])->first();
}

/** Outbox rows of a type (optionally for one recipient type), oldest first. @return list<object> */
function bookingsOutbox(string $type, ?string $recipientType = null): array
{
    return DB::table('outbox_events')->where('type', $type)
        ->when($recipientType !== null, fn ($q) => $q->where('recipient_type', $recipientType))
        ->orderBy('created_at')->orderBy('id')->get()->all();
}
