<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Quotations\Database\Seeders\CommissionRuleSeeder;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\CommissionRule;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\QuotationReview;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** WP-B customer price, overrides (maker-checker) and commission rules (M2 spec § 4.4, § 5). */
beforeEach(function () {
    quotationsWpSeedRules();
});

/** An approved quotation: payable 9,450,000, catering 10 % → default price 10,395,000. */
function wpbApproved(): array
{
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv'], 1000);

    return [...$s, 'q' => $q];
}

it('sets a standard price without a reason and an override with one', function () {
    $s = wpbApproved();
    $manager = staffUser(['operations_manager']);
    $this->actingAs($manager, 'staff');
    $url = "/api/v1/admin/quotations/{$s['q']->id}/pricing";

    $this->postJson($url, ['customerPrice' => 0])->assertStatus(422)->assertJsonPath('message', 'Enter a valid customer price.')->assertJsonPath('errors.customerPrice.0', 'Invalid');
    $this->postJson($url, ['customerPrice' => 10_000_000])->assertStatus(422)
        ->assertJsonPath('message', 'Explain why the price differs from the standard commission.')->assertJsonPath('errors.reason.0', 'Required');

    $this->postJson($url, ['customerPrice' => 10_395_000])->assertOk()->assertJson(['data' => ['pendingApproval' => false]]);
    $this->postJson($url, ['customerPrice' => 10_000_000, 'reason' => 'Loyal customer'])->assertOk()->assertJson(['data' => ['pendingApproval' => false]]);

    $active = PricingDecision::query()->where('quotation_id', $s['q']->id)->where('status', 'active')->sole();
    expect($active->customer_price)->toBe(10_000_000)
        ->and($active->commission)->toBe(550_000)
        ->and($active->platform_revenue)->toBe(550_000)
        ->and($active->override)->toBeTrue()
        ->and($active->commission_source)->toBe('manual')
        ->and($active->approvedById())->toBe($manager->id)
        ->and($active->checker_id)->toBeNull()
        ->and(PricingDecision::query()->where('quotation_id', $s['q']->id)->where('status', 'replaced')->count())->toBe(2);
    $log = QuotationReview::query()->where('quotation_id', $s['q']->id)->where('action', 'price_set')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($log->note)->toBe('₹1,00,000 — Loyal customer');
    $audit = AuditLog::query()->where('action', 'pricing.customer_price_set')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($audit->before)->toBe(['customerPrice' => 10_395_000])
        ->and($audit->after)->toEqualCanonicalizing(['customerPrice' => 10_000_000, 'override' => true]);
});

it('needs approval before setting a price', function () {
    $s = quotationsWpScene();
    $q = quotationsSubmitted($s['inv']);
    $this->actingAs(staffUser(['operations_manager']), 'staff')
        ->postJson("/api/v1/admin/quotations/{$q->id}/pricing", ['customerPrice' => 100])
        ->assertStatus(409)->assertJsonPath('message', 'Approve the quotation before setting the customer price.');
});

it('forbids a price below the partner payable without pricing.override', function () {
    $s = wpbApproved();
    $this->actingAs($s['executive'], 'staff')
        ->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing", ['customerPrice' => 9_000_000, 'reason' => 'Match a rival'])
        ->assertForbidden()->assertJsonPath('message', 'A customer price below the partner payable amount needs a pricing approver.');
});

it('queues an override for a second person, with a task and notifications', function () {
    $s = wpbApproved();
    $zed = staffUser(['operations_manager']);
    $zed->forceFill(['name' => 'Zed Approver'])->save();
    $amy = staffUser(['operations_manager']);
    $amy->forceFill(['name' => 'Amy Approver'])->save();
    $this->actingAs($s['executive'], 'staff');
    $url = "/api/v1/admin/quotations/{$s['q']->id}/pricing";

    $this->postJson($url, ['customerPrice' => 11_000_000, 'reason' => 'Premium date'])->assertOk()->assertJson(['data' => ['pendingApproval' => true]]);
    $pending = PricingDecision::query()->where('quotation_id', $s['q']->id)->where('status', 'pending_approval')->sole();
    expect($pending->maker_id)->toBe($s['executive']->id)
        ->and($pending->approvedById())->toBeNull()
        ->and(PricingDecision::query()->where('quotation_id', $s['q']->id)->where('status', 'active')->value('customer_price'))->toBe(10_395_000);

    $task = quotationsWpTask("override:{$pending->id}");
    expect($task->title)->toBe("Approve price override on {$s['q']->reference}")
        ->and($task->assignee_id)->toBe($amy->id)
        ->and($task->priority)->toBe('high');
    $out = quotationsWpOutbox('quotation_submitted');
    expect(collect($out)->pluck('recipient_id')->all())->toContain($amy->id, $zed->id)
        ->and($out[0]->title)->toBe("Price override to approve: {$s['q']->reference}")
        ->and($out[0]->body)->toBe('₹1,03,950 → ₹1,10,000: Premium date');
    expect(AuditLog::query()->where('action', 'pricing.override_requested')->exists())->toBeTrue();

    $this->postJson($url, ['customerPrice' => 11_500_000, 'reason' => 'Again'])->assertStatus(409)
        ->assertJsonPath('message', 'A price override is already waiting for approval.');

    // Maker-checker: the maker cannot decide; another approver can.
    forgetGuards();
    $this->actingAs($amy, 'staff')->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$pending->id}/decision", ['approve' => true, 'note' => 'Fine'])->assertNoContent();
    $pending->refresh();
    expect($pending->status)->toBe(PricingStatus::Active)
        ->and($pending->checker_id)->toBe($amy->id)
        ->and($pending->decided_note)->toBe('Fine')
        ->and(PricingDecision::query()->where('quotation_id', $s['q']->id)->where('status', 'active')->count())->toBe(1)
        ->and(quotationsWpTask("override:{$pending->id}")->status)->toBe('done')
        ->and(AuditLog::query()->where('action', 'pricing.override_approved')->value('reason'))->toBe('Fine');
    $this->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$pending->id}/decision", ['approve' => true])->assertStatus(409)
        ->assertJsonPath('message', 'There is no pending override with this id.');
});

it('refuses self-approval of an override, super admins included, and the database enforces it', function () {
    $s = wpbApproved();
    $super = staffUser(['super_admin']);
    $decision = new PricingDecision;
    $decision->forceFill([
        'quotation_id' => $s['q']->id, 'quotation_version' => 1, 'partner_payable' => 9_450_000, 'commission' => 1, 'customer_price' => 9_450_001,
        'platform_revenue' => 1, 'commission_source' => 'manual', 'override' => true, 'override_reason' => 'x', 'status' => PricingStatus::PendingApproval,
        'maker_id' => $super->id, 'maker_name' => $super->name,
    ])->save();

    $this->actingAs($super, 'staff')->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$decision->id}/decision", ['approve' => true])
        ->assertForbidden()->assertJsonPath('message', 'You cannot approve your own override.');

    expect(fn () => DB::table('pricing_decisions')->where('id', $decision->id)->update(['checker_id' => $super->id]))->toThrow(QueryException::class);
});

it('rejects an override and keeps the current price', function () {
    $s = wpbApproved();
    $this->actingAs($s['executive'], 'staff')->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing", ['customerPrice' => 11_000_000, 'reason' => 'Premium'])->assertOk();
    $pending = PricingDecision::query()->where('status', 'pending_approval')->sole();
    forgetGuards();

    $this->actingAs(staffUser(['operations_manager']), 'staff');
    $this->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$pending->id}/decision", ['approve' => 'yes'])->assertStatus(422);
    $this->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$pending->id}/decision", ['approve' => false, 'note' => 'No'])->assertNoContent();
    expect($pending->refresh()->status)->toBe(PricingStatus::Rejected)
        ->and(PricingDecision::query()->where('status', 'active')->value('customer_price'))->toBe(10_395_000);
    forgetGuards();

    $this->actingAs($s['executive'], 'staff')->postJson("/api/v1/admin/quotations/{$s['q']->id}/pricing/{$pending->id}/decision", ['approve' => true])->assertForbidden();
});

it('lists and validates commission rules', function () {
    $this->actingAs(staffUser(['accounts']), 'staff');
    $rules = $this->getJson('/api/v1/admin/commission-rules')->assertOk()->json('data');
    expect($rules)->toHaveCount(5)->and($rules[0]['scope'])->toBe('default')->and($rules[0]['rateBp'])->toBe(1200);
    $transport = collect($rules)->firstWhere('serviceCategoryId', 'transportation');
    expect($transport['model'])->toBe('fixed_fee')->and($transport['fixedFee'])->toBe(150_000)->and($transport)->not->toHaveKey('rateBp');

    $url = '/api/v1/admin/commission-rules';
    $base = ['scope' => 'service_category', 'serviceCategoryId' => 'decoration', 'model' => 'percentage', 'rateBp' => 900, 'active' => true, 'effectiveFrom' => '2026-12-01'];
    $this->postJson($url, [...$base, 'rateBp' => 6000])->assertStatus(422)->assertJsonPath('message', 'Rate must be between 0% and 50%.');
    $this->postJson($url, [...$base, 'model' => 'fixed_fee', 'rateBp' => null])->assertStatus(422)->assertJsonPath('message', 'Enter the fixed fee.');
    $this->postJson($url, [...$base, 'serviceCategoryId' => null])->assertStatus(422)->assertJsonPath('message', 'Choose the service category.');
    $this->postJson($url, [...$base, 'serviceCategoryId' => 'unicorns'])->assertStatus(422)->assertJsonPath('errors.serviceCategoryId.0', 'Unknown service category.');
    $this->postJson($url, [...$base, 'scope' => 'partner', 'serviceCategoryId' => null])->assertStatus(422)->assertJsonPath('message', 'Choose the partner.');
    $this->postJson($url, [...$base, 'effectiveFrom' => 'soon'])->assertStatus(422)->assertJsonValidationErrors(['effectiveFrom']);

    $created = $this->postJson($url, [...$base, 'partnerId' => 'ignored', 'reason' => 'New category'])->assertCreated()->json('data');
    expect($created)->toMatchArray(['scope' => 'service_category', 'serviceCategoryId' => 'decoration', 'rateBp' => 900, 'version' => 1])
        ->and($created)->not->toHaveKey('partnerId');
    expect(AuditLog::query()->where('action', 'commission.rule_created')->value('entity_label'))->toBe('service_category');

    $partner = sourcingPartner('catering');
    $updated = $this->putJson("{$url}/{$created['id']}", ['scope' => 'partner', 'partnerId' => $partner->id, 'model' => 'fixed_fee', 'fixedFee' => 200_000, 'active' => false, 'effectiveFrom' => '2026-12-05', 'reason' => 'Moved'],
        ['If-Unmodified-Since-Version' => '1'])->assertOk()->json('data');
    expect($updated)->toMatchArray(['scope' => 'partner', 'partnerId' => $partner->id, 'fixedFee' => 200_000, 'active' => false, 'version' => 2])
        ->and($updated)->not->toHaveKey('serviceCategoryId')
        ->and($updated)->not->toHaveKey('rateBp');
    $audit = AuditLog::query()->where('action', 'commission.rule_changed')->sole();
    expect($audit->before['scope'])->toBe('service_category')->and($audit->after['scope'])->toBe('partner')->and($audit->reason)->toBe('Moved');
    $this->putJson("{$url}/{$created['id']}", $base, ['If-Unmodified-Since-Version' => '1'])->assertStatus(409);
    $this->putJson("{$url}/01JZZZZZZZZZZZZZZZZZZZZZZZ", $base)->assertNotFound();
});

it('lets finance viewers read rules but only commissions.manage change them', function () {
    $this->actingAs(quotationsWpStaffWith(['internal.finance.view']), 'staff');
    $this->getJson('/api/v1/admin/commission-rules')->assertOk();
    $this->postJson('/api/v1/admin/commission-rules', ['scope' => 'default', 'model' => 'percentage', 'rateBp' => 100, 'effectiveFrom' => '2026-12-01'])->assertForbidden();
    forgetGuards();
    $this->actingAs(sourcingExecutive(), 'staff')->getJson('/api/v1/admin/commission-rules')->assertForbidden();
});

it('seeds commission rules only into an empty table', function () {
    expect(CommissionRule::query()->count())->toBe(5);
    CommissionRule::query()->where('scope', 'default')->update(['rate_bp' => 1500]);
    (new CommissionRuleSeeder)->run();
    expect(CommissionRule::query()->count())->toBe(5)
        ->and(CommissionRule::query()->where('scope', 'default')->value('rate_bp'))->toBe(1500);
});
