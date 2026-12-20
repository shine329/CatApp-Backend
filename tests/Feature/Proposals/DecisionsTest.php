<?php

declare(strict_types=1);

use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Support\ProposalSummaries;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Customer decisions from the app and recorded by staff (M2 spec § 4.6,
 * § 4.7; § 10 "Decisions (WP-C)").
 */

/**
 * The § 3.4 golden package published to an app customer: line-1 customer
 * 1,120,000 / partner 1,000,000 (+ optional `line-1:o1` ₹1,000 + 18 %),
 * line-2 560,000 / 500,000; 10 % package discount; 30 % advance.
 *
 * @return array{token: string, event: Event, proposal: Proposal, quotations: list<Quotation>, ops: User}
 */
function proposalsTGolden(array $version = []): array
{
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering', 'photography'], ['customer' => $app['customer']]);
    $make = function (string $service, int $payable, int $price, bool $extra) use ($event): Quotation {
        $inv = sourcingInvitation(sourcingServiceRequest($event, $service), sourcingPartner($service));
        $q = quotationsSubmitted($inv, quotationsContent([
            'items' => [['id' => 'i1', 'name' => 'Service', 'method' => 'fixed', 'quantity' => 1, 'unit' => 'lot', 'unitPrice' => $payable, 'discountBp' => 0, 'taxBp' => 0]],
            'optional' => $extra ? [['id' => 'o1', 'title' => 'Dessert bar', 'description' => '', 'price' => 100_000, 'taxBp' => 1800]] : [],
        ]));

        return quotationsApproved($q, customerPrice: $price);
    };
    $qs = [$make('catering', 1_000_000, 1_120_000, true), $make('photography', 500_000, 560_000, false)];
    $proposal = proposalsPublished($event, $qs, [
        'version' => $version,
        'package' => ['discount' => ['label' => 'Bundle', 'type' => 'percent', 'value' => 1000]],
    ]);

    return ['token' => $app['token'], 'event' => $event->refresh(), 'proposal' => $proposal, 'quotations' => $qs, 'ops' => proposalsTOps()];
}

function proposalsTDecide(string $token, string $proposalId, array $body, ?string $key = null): TestResponse
{
    return eventsApp($token, 'POST', "/proposals/{$proposalId}/decision", $body, proposalsTKey($key));
}

// ------------------------------------------------------------------ app reads

it('lists and shows published proposals to the owner only', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];

    $list = eventsApp($g['token'], 'GET', "/events/{$g['event']->id}/proposals")->assertOk()->json('data');
    expect($list)->toHaveCount(1)
        ->and($list[0]['id'])->toBe($p->id)
        ->and($list[0]['status'])->toBe('published')
        ->and($list[0]['canRespond'])->toBeTrue()
        ->and($list[0]['expired'])->toBeFalse()
        ->and($list[0]['acceptedPackageId'])->toBeNull()
        ->and($list[0]['packages'][0]['totals']['total'])->toBe(1_512_000);

    // Another customer.
    $stranger = customerSignIn('9876500999')['token'];
    eventsApp($stranger, 'GET', "/proposals/{$p->id}")->assertNotFound()->assertJsonPath('message', 'Proposal not found.');
    eventsApp($stranger, 'GET', "/events/{$g['event']->id}/proposals")->assertNotFound()->assertJsonPath('message', 'Event not found.');
    proposalsTDecide($stranger, $p->id, ['kind' => 'decline'])->assertNotFound();

    // Drafts are never shown.
    $draft = proposalsTCreate($g['ops'], $g['event']->id);
    eventsApp($g['token'], 'GET', "/proposals/{$draft['id']}")->assertNotFound();
    eventsApp($g['token'], 'GET', "/events/{$g['event']->id}/proposals")->assertJsonCount(1, 'data');
});

it('records one viewed decision on the first open', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];

    eventsApp($g['token'], 'GET', "/proposals/{$p->id}")->assertOk()->assertJsonPath('data.status', 'published');
    eventsApp($g['token'], 'GET', "/proposals/{$p->id}")->assertOk();

    $views = CustomerDecision::query()->where('proposal_id', $p->id)->get();
    expect($views)->toHaveCount(1)
        ->and($views[0]->kind)->toBe(DecisionKind::Viewed)
        ->and($views[0]->channel->value)->toBe('mobile_app')
        ->and($views[0]->channel_detail)->toBe('customer_app')
        ->and($p->refresh()->status)->toBe(ProposalStatus::Viewed)
        ->and(ActivityEntry::query()->where('subject_type', 'decision')->count())->toBe(0);
    expect($g['event']->refresh()->status_customer)->toBe('awaiting_customer_decision');
});

// ------------------------------------------------------------------ accept

it('accepts the whole package and records accepted lines', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];
    // A competing catering quotation is superseded by WP-B's action (no-op stub until merged).
    $res = proposalsTDecide($g['token'], $p->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])->assertOk()->json('data');

    expect($res['decision'])->toMatchArray(['kind' => 'accept', 'packageId' => 'pkg-1', 'lineIds' => ['line-1', 'line-2'], 'optionalIds' => [], 'proposalVersion' => 1])
        ->and($res['proposal']['status'])->toBe('accepted')
        ->and($res['proposal']['acceptedPackageId'])->toBe('pkg-1')
        ->and($res['proposal']['acceptedLineIds'])->toBe(['line-1', 'line-2'])
        ->and($res['proposal']['canRespond'])->toBeFalse();

    $lines = AcceptedLine::query()->where('proposal_id', $p->id)->orderBy('line_id')->get();
    expect($lines->pluck('line_payable')->all())->toBe([1_008_000, 504_000])
        ->and($lines->pluck('agreed_amount')->all())->toBe([1_008_000, 504_000])
        ->and($lines->pluck('partner_payable')->all())->toBe([1_000_000, 500_000])
        ->and($lines->pluck('commission')->all())->toBe([8_000, 4_000])
        ->and($lines->pluck('advance_amount')->all())->toBe([302_400, 151_200]);
    $decision = CustomerDecision::query()->where('kind', 'accepted')->sole();
    expect($decision->total)->toBe(1_512_000)->and($decision->actor_name)->toBe('Asha Menon');

    // Side effects.
    $booking = Booking::query()->where('accepted_line_id', $lines[0]->id)->sole();
    expect(Task::query()->where('auto_key', 'like', 'confirm-booking:%')->count())->toBe(2)
        ->and(Task::query()->where('auto_key', "confirm-booking:{$booking->id}")->value('title'))->toBe("Reconfirm partner and confirm booking {$booking->reference}")
        ->and(ActivityEntry::query()->where('title', 'like', 'Booking BKG-% created — confirmation pending')->where('internal', false)->count())->toBe(2)
        ->and(ActivityEntry::query()->where('title', 'Proposal accepted')->value('detail'))->toBe('Recommended · 2 service(s) · '.Money::formatInr(1_512_000))
        ->and(proposalsTOutbox('customer_accepted'))->not->toBeEmpty()
        ->and(proposalsTOutbox('customer_accepted')[0]->body)->toBe('2 service(s) · '.Money::formatInr(1_512_000).'. Confirm the bookings.')
        ->and(DB::table('audit_logs')->where('action', 'proposal.line_accepted')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'proposal.customer_accepted')->count())->toBe(1);

    // Event and service statuses (M3 bookings, confirmation pending).
    $event = $g['event']->refresh();
    expect($event->status_internal->value)->toBe('bookingConfirmationPending')->and($event->status_customer)->toBe('booking_confirmation_pending');
    expect(sourcingServiceRequest($event, 'catering')->status_customer)->toBe('accepted_pending_confirmation');
    eventsApp($g['token'], 'GET', "/events/{$event->id}")->assertOk()->assertJsonPath('data.status', 'booking_confirmation_pending');
});

it('stores the golden accepted-line figures for a partial acceptance with an extra', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];
    proposalsTDecide($g['token'], $p->id, ['kind' => 'partial', 'packageId' => 'pkg-1', 'lineIds' => ['line-1'], 'optionalIds' => ['line-1:o1']])
        ->assertOk()->assertJsonPath('data.proposal.status', 'partially_accepted')->assertJsonPath('data.decision.kind', 'partial');

    $line = AcceptedLine::query()->where('proposal_id', $p->id)->sole();
    expect([$line->line_payable, $line->extras_amount, $line->agreed_amount, $line->partner_payable, $line->commission, $line->advance_amount])
        ->toBe([1_120_000, 118_000, 1_238_000, 1_118_000, 120_000, 371_400])
        ->and($line->optional_ids)->toBe(['line-1:o1'])
        ->and(CustomerDecision::query()->where('kind', 'partially_accepted')->value('total'))->toBe(1_238_000);

    // The remaining line completes the package.
    proposalsTDecide($g['token'], $p->id, ['kind' => 'accept', 'packageId' => 'pkg-1', 'lineIds' => ['line-2']])
        ->assertOk()->assertJsonPath('data.proposal.status', 'accepted')
        ->assertJsonPath('data.proposal.acceptedLineIds', ['line-1', 'line-2'])
        ->assertJsonPath('data.proposal.selectedOptionalIds', ['line-1:o1']);
    expect($p->refresh()->status)->toBe(ProposalStatus::Accepted)
        ->and(AcceptedLine::query()->where('proposal_id', $p->id)->count())->toBe(2);
});

it('rejects invalid acceptances', function () {
    $g = proposalsTGolden(['allowPartialAcceptance' => false]);
    $p = $g['proposal'];

    proposalsTDecide($g['token'], $p->id, ['kind' => 'accept'])->assertStatus(422)->assertJsonPath('message', 'Choose a package.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'partial', 'packageId' => 'pkg-1'])->assertStatus(422)->assertJsonPath('message', 'Choose at least one service.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'partial', 'packageId' => 'pkg-1', 'lineIds' => ['line-1']])->assertStatus(422)
        ->assertJsonPath('message', 'This proposal must be accepted as a whole.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'accept', 'packageId' => 'pkg-1', 'lineIds' => ['nope']])->assertStatus(422)
        ->assertJsonPath('message', 'Select at least one service.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'bogus'])->assertStatus(422);
    proposalsTDecide($g['token'], $p->id, ['kind' => 'decline', 'message' => str_repeat('x', 2001)])->assertStatus(422);
    eventsApp($g['token'], 'POST', "/proposals/{$p->id}/decision", ['kind' => 'decline'])->assertStatus(400);
    expect(CustomerDecision::query()->count())->toBe(0);
});

it('rejects an optional extra of a line that is not accepted', function () {
    $g = proposalsTGolden();
    proposalsTDecide($g['token'], $g['proposal']->id, ['kind' => 'partial', 'packageId' => 'pkg-1', 'lineIds' => ['line-2'], 'optionalIds' => ['line-1:o1']])
        ->assertStatus(422)
        ->assertJsonPath('message', 'An optional extra does not belong to an accepted service in this package.')
        ->assertJsonPath('errors.optionalIds', ['line-1:o1']);
});

it('refuses a second acceptance of the same service', function () {
    $g = proposalsTGolden();
    proposalsAccepted($g['proposal'], ['line-1']);
    // A second proposal for the same services, published later.
    $second = proposalsPublished($g['event'], $g['quotations']);

    proposalsTDecide($g['token'], $second->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])
        ->assertStatus(409)->assertJsonPath('message', 'You have already chosen an option for Catering.');

    // Staff text.
    proposalsTAdmin($g['ops'], 'POST', "/proposals/{$second->id}/decisions", ['kind' => 'accepted', 'packageId' => 'pkg-1', 'channel' => 'recorded_by_staff', 'channelDetail' => 'phone'], proposalsTKey())
        ->assertStatus(409)->assertJsonPath('message', $second->publishedVersion()?->content['packages'][0]['lines'][0]['title'].': this service is already accepted.');
});

it('refuses acceptance of a withdrawn quotation or a cancelled service', function () {
    $g = proposalsTGolden();
    $title = $g['proposal']->publishedVersion()?->content['packages'][0]['lines'][0]['title'];
    $g['quotations'][0]->forceFill(['status' => 'withdrawn'])->save();
    proposalsTDecide($g['token'], $g['proposal']->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])
        ->assertStatus(409)->assertJsonPath('message', "{$title}: the partner quotation is no longer available.");

    $g['quotations'][0]->forceFill(['status' => 'approved'])->save();
    sourcingServiceRequest($g['event'], 'catering')->forceFill(['cancelled_at' => Carbon::now(), 'cancellation_reason' => 'x'])->save();
    proposalsTDecide($g['token'], $g['proposal']->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])
        ->assertStatus(409)->assertJsonPath('message', "{$title}: the service was cancelled.");
});

it('replays an idempotent decision with the same body', function () {
    $g = proposalsTGolden();
    $key = 'decision-key-0001';
    $first = proposalsTDecide($g['token'], $g['proposal']->id, ['kind' => 'accept', 'packageId' => 'pkg-1'], $key)->assertOk()->json();
    $again = proposalsTDecide($g['token'], $g['proposal']->id, ['kind' => 'accept', 'packageId' => 'pkg-1'], $key)
        ->assertOk()->assertHeader('Idempotent-Replayed', 'true')->json();

    expect($again)->toBe($first)
        ->and(CustomerDecision::query()->where('kind', 'accepted')->count())->toBe(1)
        ->and(CustomerDecision::query()->value('idempotency_key'))->toBe($key);
});

it('enforces one accepted decision per proposal version in the database', function () {
    $g = proposalsTGolden();
    $d = proposalsAccepted($g['proposal']);
    $copy = $d->replicate();
    expect(fn () => DB::transaction(fn () => $copy->save()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('customer_decisions')->where('id', $d->id)->update(['message' => 'x'])))->toThrow(QueryException::class);
    expect(CustomerDecision::query()->count())->toBe(1);
});

// ------------------------------------------------------------------ other kinds

it('records clarification, change and decline requests', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];

    proposalsTDecide($g['token'], $p->id, ['kind' => 'clarify', 'message' => ' '])->assertStatus(422)->assertJsonPath('message', 'Tell us what you would like changed.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'clarify', 'message' => 'Is the dessert bar vegan?'])
        ->assertOk()->assertJsonPath('data.proposal.status', 'changes_requested')->assertJsonPath('data.decision.kind', 'clarify');
    $decision = CustomerDecision::query()->where('kind', 'clarification_requested')->sole();
    $task = Task::query()->where('auto_key', "proposal-request:{$p->id}:{$decision->id}")->sole();
    expect($task->title)->toBe("Answer customer question: {$p->reference}")
        ->and(proposalsTOutbox('customer_clarification')[0]->title)->toBe("Customer question: {$p->reference}")
        ->and(ActivityEntry::query()->where('title', 'Changes requested')->value('detail'))->toBe('Is the dessert bar vegan?');

    // A second question while one is open is not a valid move.
    proposalsTDecide($g['token'], $p->id, ['kind' => 'modify', 'message' => 'Fewer plates'])->assertStatus(409)->assertJsonPath('message', 'This proposal can no longer be changed.');

    proposalsTDecide($g['token'], $p->id, ['kind' => 'decline', 'message' => 'Too expensive'])->assertOk()->assertJsonPath('data.proposal.status', 'declined');
    expect(proposalsTOutbox('customer_clarification')[1]->title)->toBe("Customer declined {$p->reference}");
    proposalsTDecide($g['token'], $p->id, ['kind' => 'decline'])->assertStatus(409)->assertJsonPath('message', 'This proposal can no longer be declined.');
    proposalsTDecide($g['token'], $p->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])->assertStatus(409)->assertJsonPath('message', 'This proposal can no longer be accepted.');

    // Revising answers the open request.
    proposalsTAdmin($g['ops'], 'POST', "/proposals/{$p->id}/revise")->assertOk();
    expect($task->refresh()->status)->toBe(TaskStatus::Done);
});

it('expires an overdue proposal on read and commits the expiry', function () {
    $g = proposalsTGolden(['validUntil' => Carbon::now(BusinessDate::TIMEZONE)->subDay()->toDateString()]);
    $p = $g['proposal'];

    $list = eventsApp($g['token'], 'GET', "/events/{$g['event']->id}/proposals")->assertOk()->json('data.0');
    expect($list['status'])->toBe('expired')->and($list['expired'])->toBeTrue()->and($list['canRespond'])->toBeFalse();

    proposalsTDecide($g['token'], $p->id, ['kind' => 'accept', 'packageId' => 'pkg-1'])
        ->assertStatus(409)->assertJsonPath('message', 'This proposal has expired. Ask CatApp to refresh it.');
    expect($p->refresh()->status)->toBe(ProposalStatus::Expired)
        ->and(CustomerDecision::query()->count())->toBe(0);
});

// ------------------------------------------------------------------ staff-recorded

it('records decisions for the customer from the console', function () {
    $g = proposalsTGolden();
    $p = $g['proposal'];
    $url = "/proposals/{$p->id}/decisions";
    $body = ['proposalId' => $p->id, 'kind' => 'accepted', 'packageId' => 'pkg-1', 'lineIds' => ['line-1'], 'channel' => 'recorded_by_staff', 'channelDetail' => 'phone', 'simulated' => false];

    proposalsTAdmin($g['ops'], 'POST', $url, $body)->assertStatus(400);
    proposalsTAdmin($g['ops'], 'POST', $url, [...$body, 'channel' => 'mobile_app'], proposalsTKey())->assertStatus(422)
        ->assertJsonPath('message', 'Decisions from the app are recorded by the app.');
    proposalsTAdmin($g['ops'], 'POST', $url, [...$body, 'simulated' => true], proposalsTKey())->assertStatus(422)->assertJsonPath('message', 'Simulation is not available.');
    proposalsTAdmin($g['ops'], 'POST', $url, [...$body, 'channelDetail' => 'pigeon'], proposalsTKey())->assertStatus(422)
        ->assertJsonPath('message', 'Choose how the customer told you.')->assertJsonPath('errors.channelDetail.0', 'Invalid');
    proposalsTAdmin($g['ops'], 'POST', $url, [...$body, 'packageId' => 'nope'], proposalsTKey())->assertStatus(422)
        ->assertJsonPath('message', 'Choose the package the customer accepted.');

    $res = proposalsTAdmin($g['ops'], 'POST', $url, $body, proposalsTKey())->assertOk()->json('data');
    expect($res['bookingIds'])->toBe(Booking::query()->pluck('id')->all())->and($res['bookingIds'])->toHaveCount(1)->and($res['acceptedLineIds'])->toBe(['line-1'])->and($res['decisionId'])->toBeString();

    $d = CustomerDecision::query()->findOrFail($res['decisionId']);
    expect($d->kind)->toBe(DecisionKind::PartiallyAccepted)
        ->and($d->actor_name)->toBe("Asha Menon via {$g['ops']->name}")
        ->and($d->actor_type)->toBe('staff')
        ->and($d->recorded_by_id)->toBe($g['ops']->id)
        ->and($d->channel_detail)->toBe('phone');
    $activity = ActivityEntry::query()->where('subject_type', 'decision')->sole();
    expect($activity->title)->toBe("Customer partially accepted {$p->reference} v1")
        ->and($activity->detail)->toBe("Recorded by {$g['ops']->name}")
        ->and($activity->actor_kind)->toBe('customer')
        ->and($activity->actor_name)->toBe("Asha Menon via {$g['ops']->name}");

    // Declining after a partial acceptance is refused.
    proposalsTAdmin($g['ops'], 'POST', $url, [...$body, 'kind' => 'declined'], proposalsTKey())->assertStatus(409)
        ->assertJsonPath('message', 'The proposal is partially accepted and cannot take this decision.');
    // Workspace stub output.
    expect(ProposalSummaries::decisionsForEvent($g['event']->id)[0])
        ->toMatchArray(['id' => $d->id, 'kind' => 'partially_accepted', 'channel' => 'recorded_by_staff', 'simulated' => false]);

    // Permission: a viewer without proposals.publish / bookings.confirm.
    proposalsTAdmin(partnersStaffWith(['events.view.all']), 'POST', $url, $body, proposalsTKey())->assertForbidden();
});

it('needs a note for staff-recorded questions and refuses unpublished proposals', function () {
    $r = proposalsTReady();
    $draft = proposalsTCreate($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$draft['id']}/decisions", ['kind' => 'declined', 'channel' => 'recorded_by_staff'], proposalsTKey())
        ->assertStatus(409)->assertJsonPath('message', 'This proposal has not been published.');

    $p = proposalsPublished($r['event'], [$r['quotations']['catering']]);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p->id}/decisions", ['kind' => 'modification_requested', 'channel' => 'recorded_by_staff', 'channelDetail' => 'whatsapp'], proposalsTKey())
        ->assertStatus(422)->assertJsonPath('message', 'Record what the customer asked.');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p->id}/decisions", ['kind' => 'modification_requested', 'channel' => 'recorded_by_staff', 'channelDetail' => 'whatsapp', 'message' => 'Add a DJ'], proposalsTKey())
        ->assertOk();
    expect($p->refresh()->status)->toBe(ProposalStatus::ModificationRequested)
        ->and(Task::query()->where('auto_key', 'like', "proposal-request:{$p->id}:%")->value('title'))->toBe("Prepare proposal changes: {$p->reference}");
});
