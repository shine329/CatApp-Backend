<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\RequirementRevision;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** WP-B partner workspace (M2 spec § 4.3, § 10). */
function wpbSubmit(object $test, string $quotationId, array $body = []): TestResponse
{
    return $test->postJson("/api/v1/partner/quotations/{$quotationId}/submit", $body, quotationsWpKey());
}

it('hides another partner\'s requests and quotations behind 404', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $other = sourcingPartner('catering');
    $this->actingAs(sourcingPartnerUser($other), 'partner');

    $this->getJson("/api/v1/partner/requests/{$s['inv']->id}")->assertNotFound()->assertJsonPath('message', 'Request not found.');
    $this->postJson("/api/v1/partner/requests/{$s['inv']->id}/respond", ['kind' => 'accept'])->assertNotFound();
    $this->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent())->assertNotFound();
    $this->getJson("/api/v1/partner/quotations/{$q->id}")->assertNotFound()->assertJsonPath('message', 'Quotation not found.');
    $this->putJson("/api/v1/partner/quotations/{$q->id}/draft", quotationsContent())->assertNotFound();
    wpbSubmit($this, $q->id)->assertNotFound();
    $this->postJson("/api/v1/partner/quotations/{$q->id}/withdraw", ['reason' => 'x'])->assertNotFound();
    $this->postJson("/api/v1/partner/quotations/{$q->id}/duplicate")->assertNotFound();
    expect($this->getJson('/api/v1/partner/requests')->assertOk()->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/partner/quotations')->assertOk()->json('data'))->toBe([]);
});

it('keeps staff out of the partner workspace', function () {
    $this->actingAs(staffUser(), 'partner')->getJson('/api/v1/partner/requests')->assertForbidden();
});

it('marks a request viewed once and reports changed requirements before marking them seen', function () {
    $s = quotationsWpScene();
    RequirementRevision::query()->create([
        'service_request_id' => $s['sr']->id, 'version' => 2, 'answers' => ['guests' => 300], 'notes' => '', 'schema_version' => $s['sr']->schema_version,
        'changed_by_type' => 'staff', 'changed_by_id' => $s['executive']->id, 'changed_by_name' => 'Asha', 'reason' => 'More guests', 'material' => true,
    ]);
    $this->actingAs($s['user'], 'partner');

    $first = $this->getJson("/api/v1/partner/requests/{$s['inv']->id}")->assertOk()->json('data');
    expect($first['invitation']['status'])->toBe('viewed')
        ->and($first['requirementsChanged'])->toBeTrue()
        ->and($first['service']['requirementVersion'])->toBe(2)
        ->and($first['event']['approximateLocation'])->toBe('Kochi');

    $second = $this->getJson("/api/v1/partner/requests/{$s['inv']->id}")->assertOk()->json('data');
    expect($second['requirementsChanged'])->toBeFalse()
        ->and($second['invitation']['requirementVersionSeen'])->toBe(2);

    $entries = DB::table('activity_entries')->where('subject_id', $s['inv']->id)->get();
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->title)->toBe("{$s['partner']->business_name} viewed the request")
        ->and($entries[0]->actor_kind)->toBe('partner')
        ->and($entries[0]->actor_name)->toBe($s['partner']->business_name)
        ->and((bool) $entries[0]->internal)->toBeTrue();
});

it('never shows customer identity, venue or budget to partners', function () {
    $s = quotationsWpScene(eventOptions: ['location' => 'Le Meridien, Marine Drive, Kochi']);
    DB::table('events')->where('id', $s['event']->id)->update(['venue_name' => 'Secret Hall', 'venue_address' => '12 Hidden Lane', 'budget_amount' => 77_700_000]);
    $q = quotationsApproved($s['inv']);
    $this->actingAs($s['user'], 'partner');

    foreach ([
        $this->getJson("/api/v1/partner/requests/{$s['inv']->id}")->assertOk()->json('data'),
        $this->getJson('/api/v1/partner/requests')->assertOk()->json('data'),
        $this->getJson("/api/v1/partner/quotations/{$q->id}")->assertOk()->json('data'),
        $this->getJson('/api/v1/partner/quotations')->assertOk()->json('data'),
        $this->getJson('/api/v1/partner/overview')->assertOk()->json('data'),
    ] as $payload) {
        $json = json_encode($payload);
        $keys = quotationsWpKeys($payload);
        expect($keys)->not->toContain('pricing')
            ->and($keys)->not->toContain('reviewLog')
            ->and($keys)->not->toContain('negotiationNotes')
            ->and($keys)->not->toContain('customerName')
            ->and($keys)->not->toContain('budget')
            ->and($keys)->not->toContain('venueName')
            ->and($keys)->not->toContain('commission')
            ->and($json)->not->toContain($s['event']->customer->name)
            ->and($json)->not->toContain($s['event']->customer->phone_e164)
            ->and($json)->not->toContain('Secret Hall')
            ->and($json)->not->toContain('Hidden Lane')
            ->and($json)->not->toContain('Marine Drive');
    }
    $view = $this->getJson("/api/v1/partner/requests/{$s['inv']->id}")->json('data');
    expect($view['event']['approximateLocation'])->toBe('Kochi');
});

it('records partner responses with exact messages, tasks and notifications', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $url = "/api/v1/partner/requests/{$s['inv']->id}/respond";

    $this->postJson($url, ['kind' => 'decline', 'reason' => '  '])->assertStatus(422)
        ->assertJsonPath('message', 'Tell CatApp why you are declining.')->assertJsonPath('errors.reason.0', 'Required');
    $this->postJson($url, ['kind' => 'clarify'])->assertStatus(422)
        ->assertJsonPath('message', 'Type your question.')->assertJsonPath('errors.question.0', 'Required');
    $this->postJson($url, ['kind' => 'maybe'])->assertStatus(422);

    $this->postJson($url, ['kind' => 'clarify', 'question' => 'Is there a kitchen?'])->assertNoContent();
    $inv = $s['inv']->refresh();
    expect($inv->status)->toBe(InvitationStatus::ClarificationRequested)
        ->and($inv->clarification_question)->toBe('Is there a kitchen?')
        ->and($inv->responded_at)->not->toBeNull();
    $task = quotationsWpTask("partner-question:{$inv->id}");
    expect($task->title)->toBe("Answer {$s['partner']->business_name}'s question")
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id);
    $out = quotationsWpOutbox('partner_response');
    expect($out)->toHaveCount(1)
        ->and($out[0]->recipient_id)->toBe($s['executive']->id)
        ->and($out[0]->title)->toBe("{$s['partner']->business_name} has a question")
        ->and($out[0]->body)->toBe("{$s['event']->reference} · Catering");
    expect(AuditLog::query()->where('action', 'invitation.responded')->where('entity_id', $inv->id)->exists())->toBeTrue();

    $this->postJson($url, ['kind' => 'decline', 'reason' => 'Fully booked'])->assertNoContent();
    expect(DB::table('activity_entries')->where('title', "{$s['partner']->business_name} declined: Fully booked")->exists())->toBeTrue();
    // Declined is final: the machine refuses another response.
    $this->postJson($url, ['kind' => 'accept'])->assertStatus(409)
        ->assertJsonPath('message', 'This quotation request cannot move from "declined" to "accepted".');
});

it('creates one main draft per request: a second POST updates it', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $url = "/api/v1/partner/requests/{$s['inv']->id}/quotations";

    $first = $this->postJson($url, quotationsContent())->assertCreated()->json('data');
    expect($first['quotation']['status'])->toBe('draft')
        ->and($first['quotation']['reference'])->toStartWith('QUO-')
        ->and($first['quotation']['versions'])->toBe([])
        ->and($first['quotation']['draft']['packageName'])->toBe('Classic sadya')
        ->and($first['request']['invitation']['status'])->toBe('accepted');

    $second = $this->postJson($url, quotationsContent(['packageName' => 'Grand sadya']))->assertOk()->json('data');
    expect($second['quotation']['id'])->toBe($first['quotation']['id'])
        ->and($second['quotation']['draft']['packageName'])->toBe('Grand sadya')
        ->and(Quotation::query()->count())->toBe(1);
    expect(AuditLog::query()->where('action', 'like', 'quotation.%')->count())->toBe(0);
});

it('checks the draft shape only and keeps field keys', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $url = "/api/v1/partner/requests/{$s['inv']->id}/quotations";

    $bad = quotationsContent();
    $bad['items'][0]['unitPrice'] = 'lots';
    $bad['items'][0]['method'] = 'per_mood';
    $res = $this->postJson($url, $bad)->assertStatus(422);
    expect($res->json('errors'))->toHaveKeys(['items.0.unitPrice', 'items.0.method']);

    $dupe = quotationsContent(['charges' => [['id' => 'i1', 'kind' => 'setup', 'label' => 'Setup', 'amount' => 1000, 'taxBp' => 0]]]);
    $this->postJson($url, $dupe)->assertStatus(422)->assertJsonValidationErrors(['charges.0.id']);

    // An incomplete draft is fine (rules run at submission).
    $this->postJson($url, ['packageName' => '', 'items' => []])->assertCreated();
});

it('refuses drafts on closed requests and closed quotations', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $q = Quotation::query()->findOrFail($this->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent())->json('data.quotation.id'));

    $q->forceFill(['status' => QuotationStatus::Withdrawn])->save();
    $this->putJson("/api/v1/partner/quotations/{$q->id}/draft", quotationsContent())->assertStatus(409)
        ->assertJsonPath('message', 'This quotation is withdrawn and can no longer be edited.');

    $s['inv']->forceFill(['status' => InvitationStatus::WithdrawnByAdmin])->save();
    $this->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent())->assertStatus(409)
        ->assertJsonPath('message', 'This request is closed.');
});

it('checks the draft version header only when sent', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $data = $this->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent())->json('data.quotation');
    $url = "/api/v1/partner/quotations/{$data['id']}/draft";

    $saved = $this->putJson($url, quotationsContent(['packageName' => 'v2']), ['If-Unmodified-Since-Version' => (string) $data['version']])->assertOk()->json('data.quotation');
    expect($saved['version'])->toBe($data['version'] + 1);
    $this->putJson($url, quotationsContent(), ['If-Unmodified-Since-Version' => (string) $data['version']])->assertStatus(409);
    $this->putJson($url, quotationsContent(['packageName' => 'v3']))->assertOk();
});

it('submits with exact validation messages, needs an Idempotency-Key and replays', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $id = $this->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent(['packageName' => '', 'availabilityConfirmed' => false, 'validUntil' => '2020-01-01']))->json('data.quotation.id');

    $this->postJson("/api/v1/partner/quotations/{$id}/submit")->assertStatus(400);
    wpbSubmit($this, $id)->assertStatus(422)
        ->assertJsonPath('message', 'Package name is required. Validity date must be today or later. Confirm your availability for the event date.')
        ->assertJsonPath('errors.quotation', ['Package name is required.', 'Validity date must be today or later.', 'Confirm your availability for the event date.']);

    $this->putJson("/api/v1/partner/quotations/{$id}/draft", quotationsContent())->assertOk();
    $key = quotationsWpKey();
    $view = $this->postJson("/api/v1/partner/quotations/{$id}/submit", [], $key)->assertOk()->json('data');
    $replay = $this->postJson("/api/v1/partner/quotations/{$id}/submit", [], $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true')->json('data');
    expect($replay)->toBe($view)
        ->and($view['quotation']['status'])->toBe('submitted')
        ->and($view['quotation']['versions'])->toHaveCount(1)
        ->and($view['quotation']['versions'][0]['kind'])->toBe('partner_submission')
        ->and($view['quotation']['versions'][0]['total'])->toBe(9_450_000)
        ->and($view['quotation']['draft'])->not->toBeNull()
        ->and($view['request']['invitation']['status'])->toBe('quoted');

    $q = Quotation::query()->findOrFail($id);
    expect($q->current_version)->toBe(1)
        ->and(QuotationReview::query()->where('quotation_id', $id)->pluck('action')->all())->toBe(['submitted']);
    $task = quotationsWpTask("review-quote:{$id}");
    expect($task->title)->toBe("Review quotation {$q->reference}")
        ->and($task->description)->toBe("{$s['partner']->business_name} · Catering (v1)")
        ->and($task->status)->toBe('open');
    $out = quotationsWpOutbox('quotation_submitted');
    expect(collect($out)->pluck('recipient_id')->all())->toContain($s['executive']->id)
        ->and($out[0]->title)->toBe("New quotation {$q->reference}")
        ->and($out[0]->body)->toBe("{$s['partner']->business_name} · Catering · ₹94,500");
    expect(DB::table('activity_entries')->where('title', "{$s['partner']->business_name} submitted {$q->reference}")->value('detail'))->toBe('Catering · ₹94,500');
    $audit = AuditLog::query()->where('action', 'quotation.submitted')->firstOrFail();
    expect($audit->after)->toEqualCanonicalizing(['version' => 1, 'total' => 9_450_000]);
    expect($s['event']->fresh()->status_internal->value)->toBe('quotationsUnderReview');
});

it('needs a reason for revisions and keeps under_review on resubmission', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $q->forceFill(['status' => QuotationStatus::UnderReview, 'draft' => quotationsContent(['packageName' => 'Better sadya'])])->save();
    $this->actingAs($s['user'], 'partner');

    wpbSubmit($this, $q->id)->assertStatus(422)
        ->assertJsonPath('message', 'Describe what changed in this revision.')->assertJsonPath('errors.reason.0', 'Required');
    $data = wpbSubmit($this, $q->id, ['reason' => 'Added payasam'])->assertOk()->json('data.quotation');
    expect($data['status'])->toBe('under_review')
        ->and($data['versions'][1]['kind'])->toBe('partner_revision')
        ->and($data['versions'][1]['reason'])->toBe('Added payasam');
    expect(quotationsWpOutbox('quotation_submitted')[0]->title)->toBe("Revised quotation {$q->reference}");
    expect(DB::table('activity_entries')->where('title', "{$s['partner']->business_name} revised {$q->reference} (v2)")->value('detail'))
        ->toBe('Catering · ₹94,500 · Added payasam');
});

it('clears the approval and replaces pricing when an approved quotation is resubmitted', function () {
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv']);
    $q->forceFill(['draft' => quotationsContent(['packageName' => 'Revised'])])->save();
    $this->actingAs($s['user'], 'partner');

    $data = wpbSubmit($this, $q->id, ['reason' => 'New menu'])->assertOk()->json('data.quotation');
    expect($data['status'])->toBe('submitted')
        ->and($data)->not->toHaveKey('approvedVersion');
    expect(PricingDecision::query()->where('quotation_id', $q->id)->pluck('status')->map(fn ($s) => $s->value)->all())->toBe(['replaced']);
});

it('completes the revision task and the follow-up task once nobody else is pending', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    app(AutoTasks::class)->open("revision:{$q->id}", 'Follow up');
    app(AutoTasks::class)->open("followup-partners:{$s['sr']->id}", 'Follow up partners');
    $q->forceFill(['status' => QuotationStatus::RevisionRequested, 'draft' => quotationsContent()])->save();
    $this->actingAs($s['user'], 'partner');

    wpbSubmit($this, $q->id, ['reason' => 'Fixed'])->assertOk()->assertJsonPath('data.quotation.status', 'submitted');
    expect(quotationsWpTask("revision:{$q->id}")->status)->toBe('done')
        ->and(quotationsWpTask("followup-partners:{$s['sr']->id}")->status)->toBe('done');
});

it('refuses submission for closed requests, missing drafts and live acceptances', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner');
    $q = quotationsSubmitted($s['inv']);
    wpbSubmit($this, $q->id, ['reason' => 'x'])->assertStatus(409)->assertJsonPath('message', 'Nothing to submit — save your quotation first.');

    $scenario = sourcingScenario();
    $accepted = $scenario['quotations']['catering'];
    proposalsAccepted($scenario['proposal']);
    $accepted->forceFill(['draft' => quotationsContent()])->save();
    $this->actingAs(sourcingPartnerUser($scenario['partners']['catering']), 'partner');
    wpbSubmit($this, $accepted->id, ['reason' => 'x'])->assertStatus(409)
        ->assertJsonPath('message', 'This quotation is part of a booking. Contact CatApp to change a confirmed booking.');
    $this->postJson("/api/v1/partner/quotations/{$accepted->id}/withdraw", ['reason' => 'x'])->assertStatus(409);
});

it('duplicates a quotation as an alternative', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs($s['user'], 'partner');

    $alt = $this->postJson("/api/v1/partner/quotations/{$q->id}/duplicate")->assertCreated()->json('data');
    expect($alt['quotation']['status'])->toBe('draft')
        ->and($alt['quotation']['alternativeOf'])->toBe($q->id)
        ->and($alt['quotation']['draft']['packageName'])->toBe('Classic sadya — alternative')
        ->and($alt['quotation']['versions'])->toBe([])
        ->and($alt['request']['quotation']['id'])->toBe($q->id)
        ->and($alt['request']['alternatives'][0]['id'])->toBe($alt['quotation']['id']);

    $again = $this->postJson("/api/v1/partner/quotations/{$alt['quotation']['id']}/duplicate")->assertCreated()->json('data.quotation');
    expect($again['alternativeOf'])->toBe($q->id);

    $empty = Quotation::query()->findOrFail($alt['quotation']['id']);
    $empty->forceFill(['draft' => null])->save();
    $this->postJson("/api/v1/partner/quotations/{$empty->id}/duplicate")->assertStatus(409)->assertJsonPath('message', 'Nothing to duplicate.');
});

it('withdraws a quotation with a reason', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    app(AutoTasks::class)->open("review-quote:{$q->id}", 'Review');
    $this->actingAs($s['user'], 'partner');

    $this->postJson("/api/v1/partner/quotations/{$q->id}/withdraw", ['reason' => ' '])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $this->postJson("/api/v1/partner/quotations/{$q->id}/withdraw", ['reason' => 'Date clash'])->assertNoContent();

    expect($q->refresh()->status)->toBe(QuotationStatus::Withdrawn)
        ->and(quotationsWpTask("review-quote:{$q->id}")->completion_note)->toBe('Withdrawn by partner')
        ->and(quotationsWpOutbox('partner_response')[0]->title)->toBe("Quotation withdrawn: {$q->reference}")
        ->and(AuditLog::query()->where('action', 'quotation.withdrawn')->value('reason'))->toBe('Date clash');
    $this->postJson("/api/v1/partner/quotations/{$q->id}/withdraw", ['reason' => 'again'])->assertStatus(409);
});

it('counts the overview and filters lists', function () {
    $s = quotationsWpScene();
    $event2 = sourcingVerifiedEvent(['catering']);
    $inv2 = sourcingInvitation(sourcingServiceRequest($event2), $s['partner'], ['sent_at' => Carbon::now()->subDay()]);
    quotationsSubmitted($inv2);
    $this->actingAs($s['user'], 'partner');

    $o = $this->getJson('/api/v1/partner/overview')->assertOk()->json('data');
    expect($o['partner']['id'])->toBe($s['partner']->id)
        ->and($o['counts'])->toBe(['newRequests' => 1, 'awaitingResponse' => 1, 'underReview' => 1, 'revisionRequested' => 0, 'upcomingBookings' => 0, 'unreadMessages' => 0])
        ->and($o['recentRequests'])->toHaveCount(2)
        ->and($o['recentRequests'][0]['invitation']['id'])->toBe($s['inv']->id);

    expect($this->getJson('/api/v1/partner/requests?filter=new')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/partner/requests?filter=open')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/partner/requests')->json('data'))->toHaveCount(2)
        ->and($this->getJson('/api/v1/partner/quotations?filter=review')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/partner/quotations?filter=draft')->json('data'))->toHaveCount(0);
});

it('keeps pricing figures away from partners even after approval', function () {
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv']);
    expect(PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::Active->value)->exists())->toBeTrue();
    $data = $this->actingAs($s['user'], 'partner')->getJson("/api/v1/partner/quotations/{$q->id}")->assertOk()->json('data');
    expect($data['quotation']['approvedVersion'])->toBe(1)
        ->and(json_encode($data))->not->toContain('10584000');
});
