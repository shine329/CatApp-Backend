<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\CommissionRule;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** WP-B quotation review (M2 spec § 4.4, § 10 "Review"). */
beforeEach(function () {
    quotationsWpSeedRules();
});

function wpbManager(string $name = 'Olivia Ops'): User
{
    $u = staffUser(['operations_manager']);
    $u->forceFill(['name' => $name])->save();

    return $u->refresh();
}

it('keeps partner drafts private to the partner', function () {
    $s = quotationsWpScene();
    $this->actingAs($s['user'], 'partner')->postJson("/api/v1/partner/requests/{$s['inv']->id}/quotations", quotationsContent())->assertCreated();
    $draft = Quotation::query()->sole();
    forgetGuards();

    $this->actingAs(wpbManager(), 'staff');
    $this->getJson("/api/v1/admin/quotations/{$draft->id}")->assertNotFound()->assertJsonPath('message', 'Quotation not found.');
    $this->postJson("/api/v1/admin/quotations/{$draft->id}/review")->assertNotFound();
    expect($this->getJson('/api/v1/admin/quotations')->assertOk()->json('data'))->toBe([]);
});

it('lists quotations by visibility with filters, search and mine', function () {
    $s = quotationsWpScene();
    $mine = quotationsSubmitted($s['inv']);
    $other = quotationsWpScene('photography');
    $theirs = quotationsApproved($other['inv']);

    // The assigned executive sees only their own event's quotation.
    $rows = $this->actingAs($s['executive'], 'staff')->getJson('/api/v1/admin/quotations')->assertOk()->json('data');
    expect(array_column($rows, 'id'))->toBe([$mine->id])
        ->and($rows[0]['eventReference'])->toBe($s['event']->reference)
        ->and($rows[0]['executive']['id'])->toBe($s['executive']->id)
        ->and($rows[0]['packageName'])->toBe('Classic sadya')
        ->and($rows[0]['total'])->toBe(9_450_000)
        ->and($rows[0]['latestVersion'])->toBe(1)
        ->and($rows[0]['optionalCount'])->toBe(1);
    forgetGuards();

    $this->actingAs(wpbManager(), 'staff');
    expect($this->getJson('/api/v1/admin/quotations')->json('meta.total'))->toBe(2)
        ->and(array_column($this->getJson('/api/v1/admin/quotations?status=approved')->json('data'), 'id'))->toBe([$theirs->id])
        ->and(array_column($this->getJson('/api/v1/admin/quotations?serviceCategoryId=photography')->json('data'), 'id'))->toBe([$theirs->id])
        ->and(array_column($this->getJson("/api/v1/admin/quotations?eventId={$s['event']->id}")->json('data'), 'id'))->toBe([$mine->id])
        ->and(array_column($this->getJson("/api/v1/admin/quotations?partnerId={$s['partner']->id}")->json('data'), 'id'))->toBe([$mine->id])
        ->and(array_column($this->getJson('/api/v1/admin/quotations?search='.urlencode($mine->reference))->json('data'), 'id'))->toBe([$mine->id])
        ->and(array_column($this->getJson('/api/v1/admin/quotations?search=photo')->json('data'), 'id'))->toBe([$theirs->id])
        ->and(array_column($this->getJson('/api/v1/admin/quotations?search=sadya')->json('data'), 'id'))->toHaveCount(2)
        ->and($this->getJson('/api/v1/admin/quotations?mine=true')->json('data'))->toBe([]);
    $this->getJson('/api/v1/admin/quotations?status=nope')->assertStatus(422);
    $this->getJson('/api/v1/admin/quotations?sort=nope')->assertStatus(422);
    $approvedRow = collect($this->getJson('/api/v1/admin/quotations')->json('data'))->firstWhere('id', $theirs->id);
    expect($approvedRow['customerPrice'])->toBe(10_584_000);
    forgetGuards();

    $this->actingAs(partnersStaffWith(['partners.view']), 'staff')->getJson('/api/v1/admin/quotations')->assertForbidden();
});

it('masks finance figures in the detail without internal.finance.view', function () {
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv']);

    $full = $this->actingAs(wpbManager(), 'staff')->getJson("/api/v1/admin/quotations/{$q->id}")->assertOk()->json('data');
    expect($full['quotation']['pricing'][0])->toMatchArray(['partnerPayable' => 9_450_000, 'commission' => 1_134_000, 'customerPrice' => 10_584_000, 'platformRevenue' => 1_134_000, 'status' => 'active'])
        ->and($full['suggestedCommission'])->toBe(945_000)
        ->and($full['commissionSource'])->toBe('service category · 10%')
        ->and($full['permissions'])->toBe(['review' => true, 'approve' => true, 'overridePrice' => true, 'seeFinance' => true])
        ->and($full['quotation'])->not->toHaveKey('draft')
        ->and($full['quotation']['versions'][0]['breakdown']['baseTotal'])->toBe(9_450_000)
        ->and($full['event']['customerName'])->toBe($s['event']->customer->name)
        ->and($full['serviceRequest']['id'])->toBe($s['sr']->id)
        ->and($full['partner']['businessName'])->toBe($s['partner']->business_name);
    forgetGuards();

    $masked = $this->actingAs($s['executive'], 'staff')->getJson("/api/v1/admin/quotations/{$q->id}")->assertOk()->json('data');
    expect($masked['quotation']['pricing'][0])->toMatchArray(['partnerPayable' => 0, 'commission' => 0, 'customerPrice' => 10_584_000, 'platformRevenue' => 0])
        ->and($masked['suggestedCommission'])->toBe(0)
        ->and($masked['commissionSource'])->toBe('')
        ->and($masked['permissions']['seeFinance'])->toBeFalse();
    forgetGuards();

    // Another executive cannot see the event at all.
    $this->actingAs(sourcingExecutive('Someone Else'), 'staff')->getJson("/api/v1/admin/quotations/{$q->id}")->assertNotFound();
});

it('compares quotations of a service request', function () {
    $s = quotationsWpScene();
    $a = quotationsApproved($s['inv']);
    $p2 = sourcingPartner('catering');
    $b = quotationsSubmitted(sourcingInvitation($s['sr'], $p2), quotationsContent([
        'advance' => ['fixedAmount' => 500_000, 'dueDays' => 3], 'availabilityNote' => 'Kitchen on site', 'complimentary' => [['id' => 'c1', 'title' => 'Welcome drink']],
    ]));
    $p3 = sourcingPartner('catering');
    quotationsSubmitted(sourcingInvitation($s['sr'], $p3), null, ['status' => QuotationStatus::Withdrawn]);

    $data = $this->actingAs(wpbManager(), 'staff')->getJson("/api/v1/admin/service-requests/{$s['sr']->id}/comparison")->assertOk()->json('data');
    expect($data['eventId'])->toBe($s['event']->id)
        ->and($data['service']['id'])->toBe($s['sr']->id)
        ->and(array_column($data['columns'], 'quotationId'))->toBe([$a->id, $b->id]);
    [$ca, $cb] = $data['columns'];
    expect($ca)->toMatchArray(['base' => 9_000_000, 'taxes' => 450_000, 'total' => 9_450_000, 'customerPrice' => 10_584_000, 'partnerPayable' => 9_450_000, 'advance' => '30%', 'availability' => 'Confirmed'])
        ->and($ca['optional'])->toBe([['title' => 'Dessert bar', 'price' => 100_000]])
        ->and($cb)->toMatchArray(['partnerPayable' => 9_450_000, 'advance' => '₹5,000', 'availability' => 'Confirmed — Kitchen on site', 'complimentary' => ['Welcome drink']])
        ->and($cb)->not->toHaveKey('customerPrice');
    forgetGuards();

    $exec = $this->actingAs($s['executive'], 'staff')->getJson("/api/v1/admin/service-requests/{$s['sr']->id}/comparison")->assertOk()->json('data');
    expect($exec['columns'][0])->not->toHaveKey('partnerPayable');
});

it('starts a review once and requests a revision with line comments', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    app(AutoTasks::class)->open("review-quote:{$q->id}", 'Review');
    $this->actingAs($s['executive'], 'staff');

    $this->postJson("/api/v1/admin/quotations/{$q->id}/review")->assertNoContent();
    $this->postJson("/api/v1/admin/quotations/{$q->id}/review")->assertNoContent();
    expect($q->refresh()->status)->toBe(QuotationStatus::UnderReview)
        ->and(QuotationReview::query()->where('quotation_id', $q->id)->where('action', 'review_started')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'quotation.review_started')->count())->toBe(1);

    $url = "/api/v1/admin/quotations/{$q->id}/request-revision";
    $this->postJson($url, ['message' => ' '])->assertStatus(422)->assertJsonPath('message', 'Tell the partner what to change.');
    $this->postJson($url, ['message' => 'Cheaper please', 'lineComments' => [['itemId' => 'zz', 'comment' => 'what?'], ['itemId' => 'i1', 'comment' => ' ']]])
        ->assertStatus(422)->assertJsonPath('message', 'A line comment refers to a line that is not in the latest version.')->assertJsonPath('errors.lineComments', ['zz']);
    $this->postJson($url, ['message' => 'Cheaper please', 'lineComments' => [['itemId' => 'i1', 'comment' => str_repeat('x', 1001)]]])
        ->assertStatus(422)->assertJsonPath('message', 'Line comments are limited to 1,000 characters.');

    $this->postJson($url, ['message' => 'Cheaper please', 'lineComments' => [['itemId' => 'i1', 'comment' => ' Lower the plate price '], ['itemId' => 'o1', 'comment' => '']]])->assertNoContent();
    $q->refresh();
    expect($q->status)->toBe(QuotationStatus::RevisionRequested)
        ->and($q->revision_request['message'])->toBe('Cheaper please')
        ->and($q->revision_request['byName'])->toBe('CatApp care')
        ->and($q->revision_request['lineComments'])->toBe([['itemId' => 'i1', 'comment' => 'Lower the plate price']])
        ->and(quotationsWpTask("review-quote:{$q->id}")->completion_note)->toBe('Revision requested')
        ->and(quotationsWpTask("revision:{$q->id}")->status)->toBe('open');
    $out = quotationsWpOutbox('revision_requested');
    expect($out)->toHaveCount(1)
        ->and($out[0]->recipient_id)->toBe($s['user']->id)
        ->and($out[0]->dedupe_key)->toBe("revision:{$q->id}:1");

    // The partner sees the request, never the internal log.
    forgetGuards();
    $view = $this->actingAs($s['user'], 'partner')->getJson("/api/v1/partner/quotations/{$q->id}")->json('data.quotation');
    expect($view['revisionRequest']['message'])->toBe('Cheaper please')->and($view)->not->toHaveKey('reviewLog');
});

it('needs quotations.review for review actions and quotations.approve to approve', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $viewer = quotationsWpStaffWith(['events.view.all']);
    $this->actingAs($viewer, 'staff');
    $this->getJson("/api/v1/admin/quotations/{$q->id}")->assertOk();
    $this->postJson("/api/v1/admin/quotations/{$q->id}/review")->assertForbidden();
    forgetGuards();
    $this->actingAs($s['executive'], 'staff')->postJson("/api/v1/admin/quotations/{$q->id}/approve", ['version' => 1])->assertForbidden();
});

it('approves with the gates in order and writes the pricing decision', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    app(AutoTasks::class)->open("review-quote:{$q->id}", 'Review');
    $manager = wpbManager();
    $this->actingAs($manager, 'staff');
    $url = "/api/v1/admin/quotations/{$q->id}/approve";

    $this->postJson($url, ['version' => 5])->assertNotFound()->assertJsonPath('message', 'Version 5 not found.');
    quotationsAddVersion($q, quotationsContent(['packageName' => 'v2']), QuotationVersionKind::PartnerRevision);
    $this->postJson($url, ['version' => 1])->assertStatus(409)->assertJsonPath('message', 'Only the latest version can be approved.');

    $this->postJson($url, ['version' => 2, 'note' => 'Good value'])->assertNoContent();
    $q->refresh();
    expect($q->status)->toBe(QuotationStatus::Approved)->and($q->approved_version)->toBe(2);
    $p = PricingDecision::query()->where('quotation_id', $q->id)->sole();
    // Catering rule 10 % (seeded) beats the default 12 %.
    expect($p->partner_payable)->toBe(9_450_000)
        ->and($p->commission)->toBe(945_000)
        ->and($p->customer_price)->toBe(10_395_000)
        ->and($p->platform_revenue)->toBe(945_000)
        ->and($p->commission_source)->toBe('service_category')
        ->and($p->commission_rule_id)->toBe(CommissionRule::query()->where('service_category_id', 'catering')->value('id'))
        ->and($p->status)->toBe(PricingStatus::Active)
        ->and($p->maker_id)->toBe($manager->id)
        ->and($p->checker_id)->toBeNull();
    expect(quotationsWpTask("review-quote:{$q->id}")->completion_note)->toBe('Approved')
        ->and(quotationsWpTask("create-proposal:{$s['event']->id}")->title)->toBe("Create a proposal for {$s['event']->reference}");
    expect(DB::table('activity_entries')->where('title', "{$q->reference} v2 approved for proposals")->value('detail'))
        ->toBe("{$s['partner']->business_name} · partner ₹94,500 · customer price ₹1,03,950");
    $audit = AuditLog::query()->where('action', 'quotation.approved')->sole();
    expect($audit->after)->toEqualCanonicalizing(['version' => 2, 'partnerPayable' => 9_450_000, 'customerPrice' => 10_395_000, 'commission' => 945_000])
        ->and($audit->reason)->toBe('Good value');
    $out = quotationsWpOutbox('quotation_approved');
    expect(collect($out)->pluck('title')->all())->toEqualCanonicalizing(["Quotation shortlisted: {$q->reference}", "Quotation approved: {$q->reference}"]);

    // Approving again replaces the active pricing (already approved: no machine check).
    $this->postJson($url, ['version' => 2])->assertNoContent();
    expect(PricingDecision::query()->where('quotation_id', $q->id)->pluck('status')->map->value->sort()->values()->all())->toBe(['active', 'replaced']);
});

it('resolves partner agreements before category rules', function () {
    $s = quotationsWpScene();
    CommissionAgreement::query()->create(['partner_id' => $s['partner']->id, 'model' => 'percentage', 'rate_bp' => 900, 'effective_from' => '2026-01-01']);
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs(wpbManager(), 'staff')->postJson("/api/v1/admin/quotations/{$q->id}/approve", ['version' => 1])->assertNoContent();
    $p = PricingDecision::query()->where('quotation_id', $q->id)->sole();
    expect($p->commission)->toBe(850_500)->and($p->commission_source)->toBe('partner_agreement');
});

it('refuses approval of unagreed negotiated versions, expired versions and cancelled services', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs(wpbManager(), 'staff');
    $url = "/api/v1/admin/quotations/{$q->id}/approve";

    $v = quotationsAddVersion($q, quotationsContent(), QuotationVersionKind::Negotiated);
    DB::statement('ALTER TABLE quotation_versions DISABLE TRIGGER quotation_versions_no_update_delete');
    DB::table('quotation_versions')->where('id', $v->id)->update(['partner_agreed' => false]);
    DB::statement('ALTER TABLE quotation_versions ENABLE TRIGGER quotation_versions_no_update_delete');
    $this->postJson($url, ['version' => 2])->assertStatus(409)
        ->assertJsonPath('message', 'Record the partner’s agreement to the negotiated version before approving it.');

    quotationsAddVersion($q->refresh(), quotationsContent(['validUntil' => Carbon::now('Asia/Kolkata')->subDay()->toDateString()]), QuotationVersionKind::PartnerRevision);
    $this->postJson($url, ['version' => 3])->assertStatus(409)->assertJsonPath('message', 'This quotation has expired.');

    quotationsAddVersion($q->refresh(), quotationsContent(), QuotationVersionKind::PartnerRevision);
    DB::table('service_requests')->where('id', $s['sr']->id)->update(['cancelled_at' => Carbon::now()]);
    $this->postJson($url, ['version' => 4])->assertStatus(409)->assertJsonPath('message', 'The service was cancelled.');

    $q->refresh()->forceFill(['status' => QuotationStatus::Rejected])->save();
    $this->postJson($url, ['version' => 4])->assertStatus(409)
        ->assertJsonPath('message', 'This quotation cannot move from "rejected" to "approved".');
});

it('rejects with a reason and tells the partner', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs($s['executive'], 'staff');
    $this->postJson("/api/v1/admin/quotations/{$q->id}/reject", ['reason' => ''])->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $this->postJson("/api/v1/admin/quotations/{$q->id}/reject", ['reason' => 'Too expensive'])->assertNoContent();
    expect($q->refresh()->status)->toBe(QuotationStatus::Rejected)
        ->and(quotationsWpOutbox('partner_response')[0]->title)->toBe("Quotation not selected: {$q->reference}")
        ->and(DB::table('activity_entries')->where('title', "{$q->reference} rejected")->value('detail'))->toBe('Too expensive');
});

it('appends stamped negotiation notes and ignores blank ones', function () {
    Carbon::setTestNow('2026-12-17 10:30:00');
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs($s['executive'], 'staff');
    $url = "/api/v1/admin/quotations/{$q->id}/negotiation-notes";

    $this->postJson($url, ['note' => '  '])->assertNoContent();
    $this->postJson($url, ['note' => 'Asked for 5% off'])->assertNoContent();
    $this->postJson($url, ['note' => 'Partner agreed to 3%'])->assertNoContent();
    expect($q->refresh()->negotiation_notes)->toBe("[2026-12-17 10:30 · Asha Executive] Asked for 5% off\n[2026-12-17 10:30 · Asha Executive] Partner agreed to 3%")
        ->and(QuotationReview::query()->where('quotation_id', $q->id)->where('action', 'negotiation_note')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'quotation.negotiation_note_added')->count())->toBe(2);
    Carbon::setTestNow();
});

it('records negotiated versions and resets an approval', function () {
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv']);
    $this->actingAs(wpbManager(), 'staff');
    $url = "/api/v1/admin/quotations/{$q->id}/negotiated-versions";
    $content = quotationsContent(['items' => [['id' => 'i1', 'name' => 'Veg buffet', 'method' => 'per_plate', 'quantity' => 200, 'unit' => 'plate', 'unitPrice' => 40_000, 'discountBp' => 0, 'taxBp' => 500]]]);

    $this->postJson($url, ['content' => $content, 'reason' => ' ', 'partnerAgreed' => true])->assertStatus(422)->assertJsonPath('message', 'Record what was negotiated.');
    $this->postJson($url, ['content' => quotationsContent(['packageName' => '']), 'reason' => 'x', 'partnerAgreed' => true])->assertStatus(422)->assertJsonPath('message', 'Package name is required.');
    $this->postJson($url, ['content' => $content, 'reason' => 'Plate price ₹400', 'partnerAgreed' => true], quotationsWpKey())->assertNoContent();

    $q->refresh();
    $v = $q->latestVersion();
    expect($q->status)->toBe(QuotationStatus::UnderReview)
        ->and($q->approved_version)->toBeNull()
        ->and($v->kind)->toBe(QuotationVersionKind::Negotiated)
        ->and($v->partner_agreed)->toBeTrue()
        ->and($v->total)->toBe(8_400_000)
        ->and($v->author_type)->toBe('staff')
        ->and(PricingDecision::query()->where('quotation_id', $q->id)->where('status', 'active')->exists())->toBeFalse()
        ->and(QuotationReview::query()->where('quotation_id', $q->id)->latest('created_at')->orderByDesc('id')->first()->note)->toBe('Negotiated version v2: Plate price ₹400 (partner agreed)')
        ->and(quotationsWpOutbox('revision_requested')[0]->title)->toBe("Negotiated terms recorded: {$q->reference}");

    // The negotiated version can now be approved.
    $this->postJson("/api/v1/admin/quotations/{$q->id}/approve", ['version' => 2])->assertNoContent();

    $q->forceFill(['status' => QuotationStatus::Withdrawn])->save();
    $this->postJson($url, ['content' => $content, 'reason' => 'again', 'partnerAgreed' => false])->assertStatus(409)
        ->assertJsonPath('message', 'A withdrawn quotation cannot be negotiated.');
});

it('moves the event through quotation statuses', function () {
    $s = quotationsWpScene();
    expect($s['event']->fresh()->status_internal->value)->toBe('collectingQuotations');
    $q = quotationsSubmitted($s['inv']);
    expect($s['inv']->refresh()->status)->toBe(InvitationStatus::Quoted);
    $this->actingAs(wpbManager(), 'staff')->postJson("/api/v1/admin/quotations/{$q->id}/approve", ['version' => 1])->assertNoContent();
    expect($s['event']->fresh()->status_internal->value)->toBe('quotationsUnderReview');
});
