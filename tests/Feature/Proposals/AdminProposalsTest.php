<?php

declare(strict_types=1);

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Task;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Staff proposal endpoints (M2 spec § 4.5; § 10 "Proposals (WP-C)").
 */

// ------------------------------------------------------------------ create

it('creates a draft pre-filled with the cheapest approved option per service', function () {
    $r = proposalsTReady(['catering', 'photography']);
    $sr = sourcingServiceRequest($r['event'], 'catering');
    // A second, cheaper catering quotation.
    $cheap = quotationsApproved(sourcingInvitation($sr, sourcingPartner('catering')), customerPrice: 9_900_000);

    $p = proposalsTCreate($r['ops'], $r['event']->id);

    expect($p['status'])->toBe('draft')
        ->and($p['reference'])->toMatch('/^PRP-\d{4}-\d{4}$/')
        ->and($p['draft']['title'])->toBe("Proposal for {$r['event']->name}")
        ->and($p['draft']['advance'])->toEqual(['basisPoints' => 3000, 'dueDays' => 3])
        ->and($p['draft']['validUntil'])->toBe(Carbon::now(BusinessDate::TIMEZONE)->addDays(14)->toDateString())
        ->and($p['draft']['packages'])->toHaveCount(1);
    $pkg = $p['draft']['packages'][0];
    expect($pkg['tier'])->toBe('essential')->and($pkg['recommended'])->toBeTrue()->and($pkg['lines'])->toHaveCount(2);
    $catering = collect($pkg['lines'])->firstWhere('serviceCategoryId', 'catering');
    expect($catering['quotationId'])->toBe($cheap->id)
        ->and($catering['customerAmount'])->toBe(9_900_000)
        ->and($catering['partnerPayable'])->toBe(9_450_000)
        ->and($catering['title'])->toContain('Catering — ');

    expect(ActivityEntry::query()->where('title', "Proposal {$p['reference']} drafted")->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'proposal.created')->exists())->toBeTrue();
});

it('creates an empty draft when nothing is approved and refuses cancelled events', function () {
    $event = sourcingVerifiedEvent();
    $ops = proposalsTOps();
    expect(proposalsTCreate($ops, $event->id)['draft']['packages'])->toBe([]);

    $event->forceFill(['cancelled_at' => Carbon::now(), 'cancellation_reason' => 'x', 'cancelled_by' => 'staff'])->save();
    proposalsTAdmin($ops, 'POST', "/events/{$event->id}/proposals")->assertStatus(409)->assertJsonPath('message', 'The event is cancelled.');
});

it('hides proposals of events the viewer cannot see', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $other = sourcingExecutive('Other Exec');

    proposalsTAdmin($other, 'GET', "/proposals/{$p['id']}")->assertNotFound()->assertJsonPath('message', 'Proposal not found.');
    proposalsTAdmin($other, 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $p['draft']])->assertNotFound();
    proposalsTAdmin($other, 'POST', "/events/{$r['event']->id}/proposals")->assertNotFound()->assertJsonPath('message', 'Event not found.');
    proposalsTAdmin($r['executive'], 'GET', "/proposals/{$p['id']}")->assertOk();
});

// ------------------------------------------------------------------ save draft

it('recomputes line money from the server and ignores tampered prices', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $draft = $p['draft'];
    $draft['packages'][0]['lines'][0]['customerAmount'] = 1;
    $draft['packages'][0]['lines'][0]['partnerPayable'] = 5;
    $draft['packages'][0]['lines'][0]['taxIncluded'] = 7;
    $draft['packages'][0]['lines'][0]['partnerId'] = 'tampered';
    $draft['title'] = 'Your catering';
    $draft['version'] = 99;

    $saved = proposalsTAdmin($r['ops'], 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $draft], ['If-Unmodified-Since-Version' => (string) $p['version']])
        ->assertOk()->json('data');
    $line = $saved['draft']['packages'][0]['lines'][0];
    expect($line['customerAmount'])->toBe(10_584_000)
        ->and($line['partnerPayable'])->toBe(9_450_000)
        ->and($line['taxIncluded'])->toBe(450_000)
        ->and($line['partnerId'])->toBe($r['quotations']['catering']->partner_id)
        ->and($saved['draft']['title'])->toBe('Your catering')
        ->and($saved['draft']['version'])->toBe(1)
        ->and($saved['version'])->toBe($p['version'] + 1);

    // Stale version header → 409.
    proposalsTAdmin($r['ops'], 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $draft], ['If-Unmodified-Since-Version' => (string) $p['version']])->assertStatus(409);
    expect(DB::table('audit_logs')->where('action', 'proposal.draft_saved')->count())->toBe(1);
});

it('keeps the client price when the pricing is for another version', function () {
    $r = proposalsTReady();
    $q = $r['quotations']['catering'];
    // Pricing pinned to v1; add a v2 without pricing.
    quotationsAddVersion($q, quotationsContent(['items' => [['id' => 'i1', 'name' => 'Veg', 'method' => 'fixed', 'quantity' => 1, 'unit' => 'lot', 'unitPrice' => 5_000_000, 'discountBp' => 0, 'taxBp' => 0]]]));
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $draft = $p['draft'];
    $draft['packages'][0]['lines'][0]['quotationVersion'] = 2;
    $draft['packages'][0]['lines'][0]['customerAmount'] = 6_000_000;

    $line = proposalsTAdmin($r['ops'], 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $draft])->assertOk()->json('data.draft.packages.0.lines.0');
    expect($line['customerAmount'])->toBe(6_000_000)->and($line['partnerPayable'])->toBe(5_000_000)->and($line['taxIncluded'])->toBe(0);
});

it('rejects duplicate services, foreign quotations, missing versions, unlinked extras and bad shapes', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $base = $p['draft'];
    $url = "/proposals/{$p['id']}/draft";

    $dup = $base;
    $dup['packages'][0]['lines'][] = [...$base['packages'][0]['lines'][0], 'id' => 'other-line'];
    proposalsTAdmin($r['ops'], 'PUT', $url, ['draft' => $dup])->assertStatus(422)->assertJsonPath('message', 'Essential: the same service is included twice.');

    $foreign = proposalsTReady();
    $bad = $base;
    $bad['packages'][0]['lines'][0]['quotationId'] = $foreign['quotations']['catering']->id;
    proposalsTAdmin($r['ops'], 'PUT', $url, ['draft' => $bad])->assertStatus(422)->assertJsonPath('message', 'A selected quotation does not belong to this event.');

    $missing = $base;
    $missing['packages'][0]['lines'][0]['quotationVersion'] = 7;
    proposalsTAdmin($r['ops'], 'PUT', $url, ['draft' => $missing])->assertStatus(422)
        ->assertJsonPath('message', "Version 7 of {$r['quotations']['catering']->reference} does not exist.");

    $extra = $base;
    $extra['packages'][0]['optional'] = [['id' => 'nope:o1', 'title' => 'Dessert bar', 'price' => 100_000, 'taxBp' => 1800]];
    proposalsTAdmin($r['ops'], 'PUT', $url, ['draft' => $extra])->assertStatus(422)
        ->assertJsonPath('errors.optional.0', 'Essential: optional extra “Dessert bar” is not linked to a service in this package.');

    $shape = $base;
    $shape['packages'][0]['tier'] = 'gold';
    $shape['validUntil'] = 'soon';
    proposalsTAdmin($r['ops'], 'PUT', $url, ['draft' => $shape])->assertStatus(422)
        ->assertJsonValidationErrors(['packages.0.tier', 'validUntil']);
});

it('only edits drafts and needs proposals.create', function () {
    $r = proposalsTReady();
    $p = proposalsTPublish($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $p['draft']])->assertStatus(409)
        ->assertJsonPath('message', 'Only drafts can be edited. Use “Revise” to start a new version.');

    $viewer = partnersStaffWith(['events.view.all']);
    proposalsTAdmin($viewer, 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $p['draft']])->assertForbidden();
});

// ------------------------------------------------------------------ notes

it('saves internal notes with limits and no-ops', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $url = "/proposals/{$p['id']}/internal-notes";

    proposalsTAdmin($r['ops'], 'PUT', $url, ['notes' => str_repeat('x', 10_001)])->assertStatus(422)
        ->assertJsonPath('message', 'Internal notes are limited to 10,000 characters.')->assertJsonPath('errors.notes.0', 'Too long');
    proposalsTAdmin($r['ops'], 'PUT', $url, ['notes' => '  Margin is thin.  '])->assertNoContent();
    proposalsTAdmin($r['ops'], 'PUT', $url, ['notes' => 'Margin is thin.'])->assertNoContent();

    expect(Proposal::query()->findOrFail($p['id'])->internal_notes)->toBe('Margin is thin.')
        ->and(DB::table('audit_logs')->where('action', 'proposal.internal_notes_changed')->count())->toBe(1);
});

// ------------------------------------------------------------------ submit & approval

it('auto-approves below the threshold', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();

    $detail = proposalsTAdmin($r['ops'], 'GET', "/proposals/{$p['id']}")->assertOk()->json('data');
    expect($detail['proposal']['status'])->toBe('approved')
        ->and($detail['proposal']['approval'])->toMatchArray(['requestedById' => $r['ops']->id, 'decidedById' => null, 'decision' => 'approved', 'note' => 'Below approval threshold — approved automatically.'])
        ->and($detail['needsApproval'])->toBeFalse()
        ->and(ActivityEntry::query()->where('title', "{$p['reference']} ready to publish")->value('detail'))->toBe('Below the approval threshold');
    expect(DB::table('proposals')->where('id', $p['id'])->value('approval_decision'))->toBe('auto_approved');
});

it('sends proposals above the threshold for approval and enforces maker-checker', function () {
    config(['catapp.sourcing.proposal.approval_threshold' => 1_000]);
    $r = proposalsTReady();
    $checker = proposalsTOps('Aarav Approver');
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();

    expect(Proposal::query()->findOrFail($p['id'])->status)->toBe(ProposalStatus::PendingApproval);
    $task = Task::query()->where('auto_key', "approve-proposal:{$p['id']}")->sole();
    expect($task->assignee_id)->toBe($checker->id)->and($task->status)->toBe(TaskStatus::Open);
    expect(collect(proposalsTOutbox('quotation_submitted'))->pluck('recipient_id')->all())->toContain($checker->id)->not->toContain($r['ops']->id);

    // The requester (also a super admin) cannot approve.
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/approval", ['approve' => true])->assertForbidden()
        ->assertJsonPath('message', 'Proposals must be approved by someone other than the requester.');
    $super = staffUser(['super_admin']);
    DB::table('proposals')->where('id', $p['id'])->update(['approval_requested_by_id' => $super->id]);
    proposalsTAdmin($super, 'POST', "/proposals/{$p['id']}/approval", ['approve' => true])->assertForbidden();
    DB::table('proposals')->where('id', $p['id'])->update(['approval_requested_by_id' => $r['ops']->id]);

    // Return needs a note.
    proposalsTAdmin($checker, 'POST', "/proposals/{$p['id']}/approval", ['approve' => false])->assertStatus(422)->assertJsonPath('message', 'Explain what needs to change.');
    proposalsTAdmin($checker, 'POST', "/proposals/{$p['id']}/approval", ['approve' => false, 'note' => 'Lower the price'])->assertNoContent();
    expect(Proposal::query()->findOrFail($p['id'])->status)->toBe(ProposalStatus::Draft)
        ->and(Task::query()->where('auto_key', "approve-proposal:{$p['id']}")->value('status'))->toBe(TaskStatus::Done)
        ->and(proposalsTOutbox('quotation_approved')[0]->title)->toBe("Proposal needs changes: {$p['reference']}");

    // Again, then approve.
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();
    proposalsTAdmin($checker, 'POST', "/proposals/{$p['id']}/approval", ['approve' => true])->assertNoContent();
    proposalsTAdmin($checker, 'POST', "/proposals/{$p['id']}/approval", ['approve' => true])->assertStatus(409)
        ->assertJsonPath('message', 'This proposal is not waiting for approval.');
    $row = Proposal::query()->findOrFail($p['id']);
    expect($row->status)->toBe(ProposalStatus::Approved)->and($row->approval_decided_by_id)->toBe($checker->id);
});

it('enforces maker-checker in the database', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    expect(fn () => DB::table('proposals')->where('id', $p['id'])->update([
        'approval_requested_by_id' => $r['ops']->id,
        'approval_decided_by_id' => $r['ops']->id,
    ]))->toThrow(QueryException::class);
});

it('reports the full validation messages on submit', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    $draft = $p['draft'];
    $draft['title'] = '';
    $draft['validUntil'] = Carbon::now(BusinessDate::TIMEZONE)->addDays(60)->toDateString();
    proposalsTAdmin($r['ops'], 'PUT', "/proposals/{$p['id']}/draft", ['draft' => $draft])->assertOk();
    // A pending override on the quotation.
    $pricing = PricingDecision::query()->where('quotation_id', $r['quotations']['catering']->id)->sole();
    $pending = $pricing->replicate();
    $pending->forceFill(['status' => PricingStatus::PendingApproval, 'customer_price' => 11_000_000])->save();

    $errors = proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertStatus(422)->json('errors.proposal');
    $q = $r['quotations']['catering'];
    $qValid = $q->versionRow(1)?->validUntil();
    expect($errors)->toContain('Proposal title is required.')
        ->toContain("Essential: proposal validity ({$draft['validUntil']}) is after the quotation validity for {$draft['packages'][0]['lines'][0]['title']} ({$qValid}).")
        ->toContain("Essential: a price override on {$q->reference} is waiting for approval.");
    expect(Proposal::query()->findOrFail($p['id'])->status)->toBe(ProposalStatus::Draft);
});

// ------------------------------------------------------------------ publish

it('publishes an immutable version with the customer snapshot', function () {
    $r = proposalsTReady(['catering', 'photography']);
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish", [], proposalsTKey())->assertStatus(409)
        ->assertJsonPath('message', 'This proposal cannot move from "draft" to "published".');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();

    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish")->assertStatus(400);
    $key = proposalsTKey();
    $published = proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish", [], $key)->assertOk()->json('data');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish", [], $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($published['status'])->toBe('published')->and($published['publishedVersion'])->toBe(1)->and($published['versions'])->toHaveCount(1);
    $row = ProposalVersion::query()->where('proposal_id', $p['id'])->sole();
    $proposal = Proposal::query()->findOrFail($p['id']);
    expect($row->customer_snapshot)->toEqual(proposalsSnapshot($row->content, $proposal))
        ->and($row->content['publishedById'])->toBe($r['ops']->id)
        ->and($row->service_request_ids)->toHaveCount(2);

    // Append-only in the database.
    // (inside a savepoint: the failed statement must not abort the test transaction)
    expect(fn () => DB::transaction(fn () => DB::table('proposal_versions')->where('id', $row->id)->update(['valid_until' => '2030-01-01'])))->toThrow(QueryException::class);

    // Side effects.
    $event = $r['event']->refresh();
    expect($event->status_internal->value)->toBe('proposalPublished')->and($event->status_customer)->toBe('quotations_available');
    $activity = ActivityEntry::query()->where('title', "Proposal {$p['reference']} v1 published to the customer")->sole();
    expect($activity->internal)->toBeFalse()->and($activity->detail)->toStartWith('1 package(s), valid until ');
    expect(proposalsTOutbox('quotationPublished', 'customer'))->toHaveCount(1)
        ->and(proposalsTOutbox('quotationPublished', 'customer')[0]->body)->toBe("{$p['reference']} for {$event->name} is ready to review.")
        ->and(proposalsTOutbox('proposal_published')[0]->recipient_id)->toBe($r['executive']->id)
        ->and(Task::query()->where('auto_key', "followup-proposal:{$p['id']}")->value('status'))->toBe(TaskStatus::Open)
        ->and(DB::table('audit_logs')->where('action', 'proposal.published')->value('after'))->toContain('@v1');
});

it('supersedes the event’s other live proposals for the same services', function () {
    $r = proposalsTReady();
    $old = proposalsPublished($r['event'], [$r['quotations']['catering']]);
    proposalsTPublish($r['ops'], $r['event']->id);

    expect($old->refresh()->status)->toBe(ProposalStatus::Superseded)
        ->and(DB::table('audit_logs')->where('action', 'proposal.superseded')->count())->toBe(1);
});

it('refuses to publish on a cancelled event', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();
    $r['event']->forceFill(['cancelled_at' => Carbon::now(), 'cancellation_reason' => 'x', 'cancelled_by' => 'staff'])->save();
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish", [], proposalsTKey())->assertStatus(409)->assertJsonPath('message', 'The event is cancelled.');
});

// ------------------------------------------------------------------ withdraw & revise

it('withdraws a proposal and hides it from the app', function () {
    $r = proposalsTReady(appCustomer: true);
    $p = proposalsTPublish($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/withdraw", ['reason' => ' '])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/withdraw", ['reason' => 'Customer changed plans'])->assertNoContent();

    expect(ActivityEntry::query()->where('title', "{$p['reference']} withdrawn")->value('internal'))->toBeTrue()
        ->and(proposalsTOutbox('supportUpdate', 'customer')[0]->title)->toBe('Your proposal was withdrawn')
        ->and(Task::query()->where('auto_key', "followup-proposal:{$p['id']}")->value('status'))->toBe(TaskStatus::Done);
    eventsApp($r['token'], 'GET', "/events/{$r['event']->id}/proposals")->assertOk()->assertJsonCount(0, 'data');
    eventsApp($r['token'], 'GET', "/proposals/{$p['id']}")->assertNotFound()->assertJsonPath('message', 'Proposal not found.');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/withdraw", ['reason' => 'Again'])->assertStatus(409);
});

it('revises from the published version and keeps it immutable', function () {
    $r = proposalsTReady(appCustomer: true);
    $p = proposalsTPublish($r['ops'], $r['event']->id);
    $revised = proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/revise")->assertOk()->json('data');

    expect($revised['status'])->toBe('draft')
        ->and($revised['draft']['version'])->toBe(2)
        ->and($revised['draft'])->not->toHaveKey('publishedAt')
        ->and($revised['draft']['changeSummary'])->toBe('')
        ->and($revised['publishedVersion'])->toBe(1)
        ->and($revised['approval'])->toBeNull()
        ->and($revised['versions'])->toHaveCount(1);

    // The app keeps showing v1, as changes_requested, not respondable (decision 7).
    $app = eventsApp($r['token'], 'GET', "/proposals/{$p['id']}")->assertOk()->json('data');
    expect($app['version'])->toBe(1)->and($app['status'])->toBe('changes_requested')->and($app['canRespond'])->toBeFalse();
    eventsApp($r['token'], 'POST', "/proposals/{$p['id']}/decision", ['kind' => 'accept', 'packageId' => $app['packages'][0]['id']], proposalsTKey())
        ->assertStatus(409)->assertJsonPath('message', 'This proposal is being updated. We will let you know when the new version is ready.');

    // Revising a draft is refused; publishing v2 notifies "revised".
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/revise")->assertStatus(409)->assertJsonPath('message', 'A draft proposal cannot be revised.');
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/submit-for-approval")->assertNoContent();
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/publish", [], proposalsTKey())->assertOk()->assertJsonPath('data.publishedVersion', 2);
    expect(ProposalVersion::query()->where('proposal_id', $p['id'])->count())->toBe(2)
        ->and(proposalsTOutbox('quotationRevised', 'customer'))->toHaveCount(1);
});

// ------------------------------------------------------------------ read endpoints

it('lists proposals with filters, search and visibility', function () {
    $r = proposalsTReady();
    $p = proposalsTPublish($r['ops'], $r['event']->id);
    $other = proposalsTReady();
    proposalsTCreate($other['ops'], $other['event']->id);

    $rows = proposalsTAdmin($r['ops'], 'GET', '/proposals')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
    expect($rows[0])->toHaveKeys(['id', 'reference', 'eventId', 'eventName', 'customerName', 'status', 'publishedVersion', 'draftVersion', 'packageCount', 'serviceCount', 'totalFrom', 'validUntil', 'updatedAt', 'executive']);
    $mine = collect($rows)->firstWhere('id', $p['id']);
    expect($mine['totalFrom'])->toBe(10_584_000)->and($mine['serviceCount'])->toBe(1)->and($mine['packageCount'])->toBe(1);

    proposalsTAdmin($r['ops'], 'GET', '/proposals?status=published')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $p['id']);
    proposalsTAdmin($r['ops'], 'GET', '/proposals?search='.urlencode($p['reference']))->assertJsonPath('meta.total', 1);
    proposalsTAdmin($r['ops'], 'GET', "/proposals?eventId={$other['event']->id}")->assertJsonPath('meta.total', 1);
    // The assigned executive sees only their event.
    proposalsTAdmin($r['executive'], 'GET', '/proposals')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $p['id']);
    proposalsTAdmin(partnersStaffWith(['partners.view']), 'GET', '/proposals')->assertForbidden();
});

it('masks partner payables without internal.finance.view', function () {
    $r = proposalsTReady();
    $p = proposalsTCreate($r['ops'], $r['event']->id);

    $finance = proposalsTAdmin($r['ops'], 'GET', "/proposals/{$p['id']}")->assertOk()->json('data');
    expect($finance['proposal']['draft']['packages'][0]['lines'][0]['partnerPayable'])->toBe(9_450_000)
        ->and($finance['options'][0]['quotations'][0]['partnerPayable'])->toBe(9_450_000)
        ->and($finance['permissions']['seeFinance'])->toBeTrue();

    $exec = proposalsTAdmin($r['executive'], 'GET', "/proposals/{$p['id']}")->assertOk()->json('data');
    expect($exec['proposal']['draft']['packages'][0]['lines'][0]['partnerPayable'])->toBe(0)
        ->and($exec['options'][0]['quotations'][0]['partnerPayable'])->toBe(0)
        ->and($exec['options'][0]['quotations'][0]['customerPrice'])->toBe(10_584_000)
        ->and($exec['permissions'])->toMatchArray(['edit' => true, 'approve' => false, 'publish' => true, 'seeFinance' => false, 'recordDecision' => true])
        ->and($exec['event']['status'])->toBe('quotationsUnderReview')
        ->and($exec['validationErrors'])->toBe([]);

    proposalsTAdmin($r['executive'], 'GET', "/events/{$r['event']->id}/proposal-options")->assertOk()
        ->assertJsonPath('data.0.serviceName', 'Catering')
        ->assertJsonPath('data.0.quotations.0.partnerPayable', 0)
        ->assertJsonPath('data.0.quotations.0.optional.0.id', 'o1');
});

it('serves the customer preview of the draft or a published version', function () {
    $r = proposalsTReady();
    $p = proposalsTPublish($r['ops'], $r['event']->id);
    proposalsTAdmin($r['ops'], 'POST', "/proposals/{$p['id']}/revise")->assertOk();

    $view = proposalsTAdmin($r['ops'], 'GET', "/proposals/{$p['id']}/customer-view")->assertOk()->json('data');
    expect($view['version']['version'])->toBe(2)
        ->and($view['version']['packages'][0]['lines'][0]['partnerPayable'])->toBe(0)
        ->and($view['reference'])->toBe($p['reference'])
        ->and($view['status'])->toBe('draft');
    proposalsTAdmin($r['ops'], 'GET', "/proposals/{$p['id']}/customer-view?version=1")->assertOk()->assertJsonPath('data.version.version', 1);
    proposalsTAdmin($r['ops'], 'GET', "/proposals/{$p['id']}/customer-view?version=5")->assertNotFound()->assertJsonPath('message', 'Version not found.');
});

// ------------------------------------------------------------------ jobs

it('expires live proposals past validity and reminds the day before', function () {
    $r = proposalsTReady();
    $today = Carbon::now(BusinessDate::TIMEZONE);
    $expiring = proposalsPublished($r['event'], [$r['quotations']['catering']], ['version' => ['validUntil' => $today->copy()->addDay()->toDateString()]]);
    $other = proposalsTReady();
    $overdue = proposalsPublished($other['event'], [$other['quotations']['catering']], ['version' => ['validUntil' => $today->copy()->subDay()->toDateString()]]);

    $this->artisan('proposals:expiring-reminders')->assertSuccessful();
    $this->artisan('proposals:expiring-reminders')->assertSuccessful();
    $reminders = proposalsTOutbox('quotationExpiring', 'customer');
    expect($reminders)->toHaveCount(1)->and($reminders[0]->title)->toBe('Your proposal expires tomorrow')
        ->and($reminders[0]->dedupe_key)->toBe("expiring:{$expiring->id}:v1");

    $this->artisan('proposals:expire')->assertSuccessful();
    expect($overdue->refresh()->status)->toBe(ProposalStatus::Expired)
        ->and($expiring->refresh()->status)->toBe(ProposalStatus::Published)
        ->and(DB::table('audit_logs')->where('action', 'proposal.expired')->count())->toBe(1);
});

it('registers the schedules', function () {
    $events = collect(app(Schedule::class)->events());
    $expire = $events->first(fn ($e) => str_contains((string) $e->command, 'proposals:expire') && ! str_contains((string) $e->command, 'reminders'));
    $remind = $events->first(fn ($e) => str_contains((string) $e->command, 'proposals:expiring-reminders'));
    expect($expire?->expression)->toBe('1 0 * * *')->and($remind?->expression)->toBe('0 9 * * *')
        ->and($expire?->timezone)->toBe('Asia/Kolkata');
});
