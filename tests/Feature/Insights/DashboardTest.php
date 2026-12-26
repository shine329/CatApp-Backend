<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Events\Domain\Priority;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\VerificationStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// M5: GET /admin/dashboard.

function insightsDashboard(User $user, string $query = ''): array
{
    return bookingsAdmin($user, 'GET', '/dashboard'.$query)->assertOk()->json('data');
}

/** Opens the list a key figure links to and returns its total. */
function insightsLinkTotal(User $user, array $kpi): int
{
    $q = $kpi['query'] ?? [];
    $path = match ($kpi['link']) {
        '/app/events' => '/events',
        '/app/bookings' => '/bookings',
        '/app/partners' => '/partners',
        '/app/quotations' => isset($q['invitations']) ? '/quotation-requests/overdue' : '/quotations',
    };
    unset($q['invitations']);
    if (isset($q['service'])) {
        $q['serviceCategoryId'] = $q['service'];
        unset($q['service']);
    }

    return bookingsAdmin($user, 'GET', $path.'?'.http_build_query($q))->assertOk()->json('meta.total');
}

/** Two executives' events in different stages, a pending booking, an overdue request and task, a partner application. */
function insightsScene(): array
{
    $s = bookingsAccepted(['catering']);
    $other = sourcingExecutive('Binu Executive');
    $soon = sourcingVerifiedEvent(['photography'], ['executive' => $other, 'date' => eventsDate(3), 'name' => 'Birthday']);
    $photographer = sourcingPartner('photography');
    sourcingInvitation(sourcingServiceRequest($soon, 'photography'), $photographer, ['deadline' => Carbon::now()->subHour()]);
    $review = sourcingVerifiedEvent(['catering'], ['executive' => $other, 'name' => 'Engagement']);
    quotationsSubmitted(sourcingInvitation(sourcingServiceRequest($review), $s['partners']['catering']));
    DB::table('tasks')->insert([
        'id' => strtolower((string) Str::ulid()), 'title' => 'Call the customer', 'event_id' => $soon->id, 'assignee_id' => $other->id,
        'status' => 'open', 'priority' => 'normal', 'due_at' => Carbon::now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    partnersMake(['verification_status' => VerificationStatus::Applied, 'account_status' => 'pending', 'business_name' => 'New Caterer']);

    return [...$s, 'other' => $other, 'soon' => $soon, 'review' => $review, 'photographer' => $photographer];
}

it('needs dashboard.view', function () {
    $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
    bookingsAdmin(partnersStaffWith(['events.view.all']), 'GET', '/dashboard')->assertForbidden();
});

it('shows figures that equal the lists they open', function (string $role, string $query) {
    $s = insightsScene();
    $user = match ($role) {
        'operations_manager' => $s['ops'],
        'customer_care' => $s['other'],
        default => staffUser([$role]),
    };
    $kpis = insightsDashboard($user, $query)['kpis'];

    expect($kpis)->not->toBe([]);
    foreach ($kpis as $kpi) {
        if ($kpi['format'] === 'count' && isset($kpi['link'])) {
            expect(insightsLinkTotal($user, $kpi))->toBe($kpi['value'], "{$role}: {$kpi['key']}");
        }
    }
})->with(['operations_manager', 'customer_care', 'partner_relations', 'accounts'])->with(['', '?serviceCategoryId=catering']);

it('gives operations the whole picture', function () {
    $s = insightsScene();
    $from = Carbon::now('Asia/Kolkata')->toDateString();
    $d = insightsDashboard($s['ops'], "?from={$from}&to={$from}");
    $kpis = collect($d['kpis'])->pluck('value', 'key')->all();

    expect($d['persona'])->toBe('operations')
        ->and($kpis)->toMatchArray(['new' => 3, 'unassigned' => 0, 'review' => 1, 'confirm' => 1, 'upcoming' => 1, 'overdue_tasks' => 1])->not->toHaveKey('gbv')
        ->and($d['finance'])->toBe(['grossBookingValue' => 10_584_000, 'platformRevenue' => 1_134_000, 'grossMarginBp' => 1071])
        ->and(collect($d['pipeline'])->sum('count'))->toBe(3)
        ->and(array_column($d['attention'], 'id'))->toBe([$s['soon']->id])
        ->and($d['attention'][0]['overdueTasks'])->toBe(1)
        ->and(array_column($d['upcoming'], 'id'))->toBe([$s['soon']->id])
        ->and($d['recentEnquiries'])->toHaveCount(3)
        ->and(array_column($d['overdueInvitations'], 'partnerName'))->toBe([$s['photographer']->business_name])
        ->and(array_column($d['partnerApplications'], 'businessName'))->toBe(['New Caterer'])
        ->and(collect($d['workload'])->firstWhere('user.id', $s['other']->id))->toMatchArray(['openEvents' => 2, 'overdueTasks' => 1])
        ->and($d['activity'])->not->toBe([])
        ->and($d)->not->toHaveKeys(['paymentQueue', 'settlementQueue']);

    $caterer = collect($d['partnerPerformance'])->firstWhere('id', $s['partners']['catering']->id);
    expect($caterer)->toMatchArray(['responseRate' => 100, 'activeBookings' => 1]);
});

it('limits an executive to their own events and hides finance', function () {
    $s = insightsScene();
    $d = insightsDashboard($s['executive']);

    expect($d['persona'])->toBe('care')
        ->and($d)->not->toHaveKey('finance')
        ->and(array_column($d['kpis'], 'key'))->not->toContain('gbv')
        ->and(collect($d['kpis'])->pluck('value', 'key')['mine'])->toBe(1)
        ->and(array_column($d['recentEnquiries'], 'id'))->toBe([$s['event']->id])
        ->and($d['upcoming'])->toBe([])
        ->and($d['overdueInvitations'])->toBe([])
        ->and($d['workload'])->toBe([])
        ->and(collect($d['activity'])->pluck('eventId')->filter()->unique()->values()->all())->toBe([$s['event']->id])
        ->and(json_encode($d))->not->toContain('margin')->not->toContain('partnerPayable');

    $mine = insightsDashboard($s['other']);
    expect(array_column($mine['myTasks'], 'title'))->toContain('Call the customer')
        ->and(collect($mine['myTasks'])->firstWhere('title', 'Call the customer')['overdue'])->toBeTrue();
});

it('puts urgent events first and leaves finished ones out of attention', function () {
    $s = insightsScene();
    $s['review']->forceFill(['priority' => Priority::Urgent])->save();
    expect(array_column(insightsDashboard($s['ops'])['attention'], 'id'))->toBe([$s['review']->id, $s['soon']->id]);

    DB::table('events')->where('id', $s['review']->id)->update(['status_internal' => 'completed']);
    expect(array_column(insightsDashboard($s['ops'])['attention'], 'id'))->toBe([$s['soon']->id]);
});

it('filters by service and leaves cancelled bookings out of the value', function () {
    $s = insightsScene();
    expect(insightsDashboard($s['ops'], '?serviceCategoryId=photography')['finance']['grossBookingValue'])->toBe(0)
        ->and(insightsDashboard($s['ops'], '?serviceCategoryId=photography')['recentEnquiries'])->toHaveCount(1)
        ->and(insightsDashboard($s['ops'], '?serviceCategoryId=catering')['overdueInvitations'])->toBe([]);

    bookingsAt($s['bookings']['catering'], BookingStatus::Cancelled);
    expect(insightsDashboard($s['ops'])['finance'])->toBe(['grossBookingValue' => 0, 'platformRevenue' => 0, 'grossMarginBp' => null]);
});

it('works with no data and rejects bad dates', function () {
    foreach (['super_admin', 'operations_manager', 'customer_care', 'accounts', 'partner_relations'] as $role) {
        expect(insightsDashboard(staffUser([$role]))['recentEnquiries'])->toBe([]);
    }
    $ops = bookingsOps();
    bookingsAdmin($ops, 'GET', '/dashboard?from=yesterday')->assertStatus(422)->assertJsonValidationErrors('from');
    bookingsAdmin($ops, 'GET', '/dashboard?from=2026-12-10&to=2026-12-01')->assertStatus(422)->assertJsonValidationErrors('to');
});
