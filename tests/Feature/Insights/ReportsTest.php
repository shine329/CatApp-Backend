<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Bookings\Models\Review;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// M5: GET /admin/reports/{kind}.

function insightsReport(User $user, string $kind, string $query = ''): array
{
    $d = bookingsAdmin($user, 'GET', "/reports/{$kind}{$query}")->assertOk()->json('data');
    $d['m'] = array_column($d['metrics'], 'value', 'key');

    return $d;
}

it('checks permissions and the report name', function () {
    $this->getJson('/api/v1/admin/reports/events')->assertUnauthorized();
    bookingsAdmin(sourcingExecutive(), 'GET', '/reports/events')->assertForbidden();
    bookingsAdmin(bookingsOps(), 'GET', '/reports/finance')->assertForbidden()->assertJsonPath('message', 'You do not have access to financial reports.');
    bookingsAdmin(bookingsOps(), 'GET', '/reports/payroll')->assertNotFound();
});

it('returns every report for an empty system', function (string $kind) {
    $d = insightsReport(staffUser(), $kind);
    expect($d)->toMatchArray(['kind' => $kind, 'dataset' => 'live'])
        ->and($d['metrics'])->not->toBe([])
        ->and($d['series'][0]['points'] ?? [])->toBe([]);
})->with(['events', 'quotations', 'care', 'partners', 'finance']);

it('reports enquiries and conversion', function () {
    $s = bookingsAccepted();
    bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    sourcingVerifiedEvent(['photography'], ['executive' => $s['executive']]);
    DB::table('events')->where('id', $s['event']->id)->update(['submitted_at' => Carbon::now()->subHours(6)]);

    $d = insightsReport($s['ops'], 'events');
    expect($d['m'])->toMatchArray(['enquiries' => 2, 'booked' => 1, 'conversion' => 50, 'cancelled' => 0, 'time_to_quote' => 6])
        ->and($d['tables'][0]['rows'])->toHaveCount(1)
        ->and($d['tables'][0]['rows'][0])->toMatchArray(['n' => 2, 'booked' => 1, 'rate' => 50])
        ->and($d['tables'][1]['rows'])->toBe([['source' => 'Phone', 'n' => 2]])
        ->and(array_sum(array_column($d['series'][0]['points'], 'y')))->toBe(2)
        ->and(insightsReport($s['ops'], 'events', '?serviceCategoryId=photography')['m']['enquiries'])->toBe(1);
});

it('uses whole IST days and fills empty months', function () {
    $ops = bookingsOps();
    $a = sourcingVerifiedEvent();
    $b = sourcingVerifiedEvent();
    // 1 Oct 00:30 IST is still 30 Sep in UTC.
    DB::table('events')->where('id', $a->id)->update(['created_at' => '2026-09-30 19:00:00']);
    DB::table('events')->where('id', $b->id)->update(['created_at' => '2026-12-05 06:00:00']);

    expect(insightsReport($ops, 'events', '?from=2026-10-01&to=2026-10-01')['m']['enquiries'])->toBe(1)
        ->and(insightsReport($ops, 'events', '?from=2026-09-01&to=2026-09-30')['m']['enquiries'])->toBe(0)
        ->and(insightsReport($ops, 'events')['series'][0]['points'])->toBe([
            ['x' => '2026-10', 'y' => 1], ['x' => '2026-11', 'y' => 0], ['x' => '2026-12', 'y' => 1],
        ]);
});

it('reports quotation requests and partner answers', function () {
    $s = sourcingScenario(['catering'], false);
    $now = Carbon::now();
    $s['invitations']['catering']->forceFill(['sent_at' => $now->copy()->subHours(4), 'responded_at' => $now])->save();
    $sr = sourcingServiceRequest($s['event']);
    $quiet = sourcingPartner('catering', 'Kochi', ['business_name' => 'Quiet Caterer']);
    sourcingInvitation($sr, $quiet);
    sourcingInvitation($sr, sourcingPartner(), ['status' => 'withdrawn_by_admin']);
    $ops = bookingsOps();

    $d = insightsReport($ops, 'quotations');
    expect($d['m'])->toMatchArray(['requests' => 2, 'received' => 1, 'response_rate' => 50, 'response_time' => 4, 'approval_rate' => 100, 'revisions' => 0])
        ->and($d['tables'][0]['rows'][0])->toMatchArray(['sent' => 2, 'got' => 1, 'rate' => 50]);

    $p = insightsReport($ops, 'partners');
    expect($p['m'])->toMatchArray(['active' => 3, 'response_rate' => 50, 'avg_response' => 4])
        ->and(collect($p['tables'][0]['rows'])->firstWhere('name', 'Quiet Caterer'))->toMatchArray(['requests' => 1, 'response' => 0, 'hours' => null, 'bookings' => 0]);
});

it('reports each executive and the care rating', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Completed);
    sourcingExecutive('Zed Idle');
    (new Review)->forceFill([
        'booking_id' => $b->id, 'partner_id' => $b->partner_id, 'event_id' => $b->event_id, 'customer_id' => $b->customer_id,
        'source' => ReviewSource::Customer, 'rating' => 5, 'text' => '', 'care_rating' => 4, 'verified' => true,
    ])->save();

    $d = insightsReport($s['ops'], 'care');
    expect($d['m'])->toMatchArray(['handled' => 1, 'unassigned' => 0, 'conversion' => 100, 'csat' => 4])
        ->and(array_column($d['tables'][0]['rows'], 'events', 'name'))->toBe([$s['executive']->name => 1, 'Zed Idle' => 0]);
});

it('reports booking values, and margin only with internal finance access', function () {
    $s = bookingsAccepted(['catering', 'photography']);
    bookingsAt($s['bookings']['photography'], BookingStatus::Cancelled);

    $d = insightsReport(staffUser(['accounts']), 'finance');
    expect($d['m'])->toMatchArray(['bookings' => 1, 'gbv' => 10_584_000, 'average' => 10_584_000, 'revenue' => 1_134_000, 'margin' => 10.7, 'cancelled' => 10_584_000])
        ->and($d['tables'][0]['rows'][0])->toMatchArray(['n' => 1, 'gbv' => 10_584_000, 'rev' => 1_134_000])
        ->and($d['series'][0]['points'][0]['y'])->toBe(10_584_000);

    $limited = insightsReport(partnersStaffWith(['reports.view', 'reports.finance', 'events.view.all']), 'finance');
    expect($limited['m'])->toHaveKey('gbv')->not->toHaveKeys(['revenue', 'margin'])
        ->and($limited['tables'][0]['rows'][0])->not->toHaveKey('rev');
});

it('counts only events the viewer can see', function () {
    $s = bookingsAccepted();
    $viewer = partnersStaffWith(['reports.view', 'reports.finance', 'events.view.assigned']);

    expect(insightsReport($viewer, 'events')['m']['enquiries'])->toBe(0)
        ->and(insightsReport($viewer, 'finance')['m']['gbv'])->toBe(0)
        ->and(insightsReport($viewer, 'quotations')['m']['requests'])->toBe(0)
        ->and(insightsReport($s['ops'], 'events')['m']['enquiries'])->toBe(1);
});
