<?php

declare(strict_types=1);

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Proposals\Domain\CustomerSnapshot;
use App\Modules\Proposals\Integration\CustomerOffers;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Support\ProposalSummaries;
use Illuminate\Support\Carbon;

/*
 * Data-minimisation contract for `/app` offers (M2 spec § 6, design § 8)
 * and the frozen integration points other packages call.
 */

const PROPOSALS_FORBIDDEN_APP_KEYS = [
    'partnerPayable', 'commission', 'platformRevenue', 'marginBp', 'expectedRevenue',
    'internalNotes', 'negotiationNotes', 'pricing', 'reviewLog', 'taxIncluded',
    'quotationId', 'quotationVersion', 'partnerId', 'approval', 'createdById', 'createdByName', 'publishedById',
    'phone', 'email', 'address', 'draft',
];

it('never sends internal fields in any /app proposal response', function () {
    $app = sourcingAppCustomer();
    $s = sourcingScenario(['catering', 'photography'], true, ['customer' => $app['customer']]);
    $p = $s['proposal'];
    $p->forceFill(['internal_notes' => 'Secret margin note'])->save();
    $token = $app['token'];

    $responses = [
        eventsApp($token, 'GET', "/events/{$s['event']->id}/proposals")->assertOk()->json(),
        eventsApp($token, 'GET', "/proposals/{$p->id}")->assertOk()->json(),
        eventsApp($token, 'POST', "/proposals/{$p->id}/decision", ['kind' => 'clarify', 'message' => 'Question'], proposalsTKey())->assertOk()->json(),
    ];
    // A second proposal, accepted.
    $second = proposalsPublished($s['event'], array_values($s['quotations']));
    $responses[] = eventsApp($token, 'POST', "/proposals/{$second->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1', 'optionalIds' => ['line-1:o1']], proposalsTKey())->assertOk()->json();
    $responses[] = eventsApp($token, 'GET', "/events/{$s['event']->id}/proposals")->assertOk()->json();

    foreach ($responses as $body) {
        // M3: an acceptance embeds `data.bookings` (the app partner snapshot carries
        // partnerId); its own contract is tests/Feature/Bookings/App/ContractTest.
        unset($body['data']['bookings']);
        $keys = proposalsTKeys($body);
        foreach (PROPOSALS_FORBIDDEN_APP_KEYS as $forbidden) {
            expect($keys)->not->toContain($forbidden);
        }
        expect(json_encode($body))->not->toContain('Secret margin note');
    }
});

it('builds the snapshot in the shape the WP0 helper expects', function () {
    $s = sourcingScenario(['catering', 'photography'], false);
    $version = proposalsVersion(array_values($s['quotations']), ['taxes' => [['label' => 'Platform GST', 'basisPoints' => 1800]], 'publishedAt' => '2026-12-17T10:00:00Z'], [
        'discount' => ['label' => 'Bundle', 'type' => 'flat', 'value' => 50_000],
        'complimentary' => [['id' => 'c1', 'title' => 'Welcome drink', 'indicativeValue' => 20_000]],
    ]);
    $p = proposalsPublished($s['event'], array_values($s['quotations']));

    $built = CustomerSnapshot::build($version, $s['event'], $p);
    expect($built)->toBe(proposalsSnapshot($version, $p))
        ->and($built['packages'][0]['totals']['discount'])->toBe(50_000)
        ->and($built['packages'][0]['lines'][0]['partnerName'])->toBe($s['partners']['catering']->business_name);
});

it('counts respondable packages and reports accepted services for the app event view', function () {
    $s = sourcingScenario(['catering', 'photography']);
    $today = BusinessDate::today();
    expect(CustomerOffers::availableOptionCount($s['event']->id, $today))->toBe(1)
        ->and(CustomerOffers::availableOptionCount($s['event']->id, Carbon::now(BusinessDate::TIMEZONE)->addDays(30)->toDateString()))->toBe(0)
        ->and(CustomerOffers::acceptedByServiceRequest($s['event']->id))->toBe([]);

    proposalsAccepted($s['proposal'], ['line-1']);
    $sr = sourcingServiceRequest($s['event'], 'catering');
    expect(CustomerOffers::availableOptionCount($s['event']->id, $today))->toBe(0)
        ->and(CustomerOffers::acceptedByServiceRequest($s['event']->id))->toBe([
            $sr->id => ['proposalId' => $s['proposal']->id, 'quotationId' => null, 'title' => 'Your wedding services'],
        ]);

    $summary = ProposalSummaries::forEvent($s['event']->id, $s['executive']);
    expect($summary)->toHaveCount(1)->and($summary[0])->toMatchArray(['id' => $s['proposal']->id, 'status' => 'partially_accepted', 'serviceCount' => 2]);
});

it('releases accepted lines of a cancelled service or event', function () {
    $s = sourcingScenario(['catering', 'photography']);
    proposalsAccepted($s['proposal']);
    $lines = AcceptedLine::query()->orderBy('line_id')->get();
    app(AutoTasks::class)->open("confirm-booking:{$lines[0]->id}", 'Confirm', related: ['type' => 'accepted_line', 'id' => $lines[0]->id, 'label' => 'x']);

    ReleaseAcceptedLines::forServiceRequest(sourcingServiceRequest($s['event'], 'catering')->id, 'Service cancelled');
    expect($lines[0]->refresh()->released_reason)->toBe('Service cancelled')
        ->and($lines[0]->released_at)->not->toBeNull()
        ->and($lines[1]->refresh()->released_at)->toBeNull()
        ->and(Task::query()->where('auto_key', "confirm-booking:{$lines[0]->id}")->value('status'))->toBe(TaskStatus::Cancelled);

    ReleaseAcceptedLines::forEvent($s['event']->id, 'Event cancelled');
    expect($lines[1]->refresh()->released_reason)->toBe('Event cancelled')
        ->and($lines[0]->refresh()->released_reason)->toBe('Service cancelled')
        ->and(CustomerOffers::acceptedByServiceRequest($s['event']->id))->toBe([]);
});
