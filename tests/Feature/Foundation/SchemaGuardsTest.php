<?php

declare(strict_types=1);

use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Quotations\Models\CommissionRule;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Models\QuotationRequestFollowUp;
use App\Shared\Money\CommissionContext;
use App\Shared\Money\CommissionResolver;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * WP0: M2 tables, their database guards (append-only triggers, partial
 * uniques, maker-checker checks), model guards, morph aliases, config and
 * the shared test helpers (M2 spec § 1, § 8, § 11.2).
 */

/** Runs a statement in a savepoint and reports whether the database refused it. */
function foundationRefused(callable $statement): bool
{
    try {
        DB::transaction(fn () => $statement());
    } catch (QueryException) {
        return true;
    }

    return false;
}

it('keeps the history tables append-only in the database and the models', function () {
    ['proposal' => $proposal, 'quotations' => $qs, 'invitations' => $invs, 'executive' => $exec] = sourcingScenario(['catering']);
    $decision = proposalsAccepted($proposal);
    QuotationRequestFollowUp::query()->create(['quotation_request_id' => $invs['catering']->id, 'by_id' => $exec->id, 'note' => 'Called']);

    foreach (['proposal_versions', 'customer_decisions', 'quotation_versions', 'quotation_reviews', 'quotation_request_follow_ups'] as $table) {
        expect(foundationRefused(fn () => DB::table($table)->update(['created_at' => Carbon::now()])))->toBeTrue("UPDATE {$table}")
            ->and(foundationRefused(fn () => DB::table($table)->delete()))->toBeTrue("DELETE {$table}");
    }

    $models = [ProposalVersion::query()->sole(), $decision, QuotationVersion::query()->first(), QuotationReview::query()->first(), QuotationRequestFollowUp::query()->sole()];
    foreach ($models as $m) {
        expect(fn () => $m->forceFill(['created_at' => Carbon::now()->addMinute()])->save())->toThrow(LogicException::class);
        expect(fn () => $m->delete())->toThrow(LogicException::class);
    }
    expect($qs['catering']->refresh()->current_version)->toBe(1);
});

it('lets accepted lines change only booking and release columns', function () {
    ['proposal' => $proposal] = sourcingScenario(['catering']);
    proposalsAccepted($proposal, null, ['line-1:o1']);
    $line = AcceptedLine::query()->sole();

    // Figures: 10,584,000 customer price + extra 118,000; partner 9,450,000 + 118,000.
    expect($line->agreed_amount)->toBe(10_702_000)
        ->and($line->partner_payable)->toBe(9_568_000)
        ->and($line->commission)->toBe(1_134_000)
        ->and($line->advance_amount)->toBe(3_210_600)
        ->and($line->optional_ids)->toBe(['line-1:o1']);

    expect(fn () => $line->forceFill(['agreed_amount' => 1])->save())->toThrow(LogicException::class);
    $line->refresh()->forceFill(['released_at' => Carbon::now(), 'released_reason' => 'Event cancelled'])->save();
    expect($line->refresh()->isLive())->toBeFalse()
        ->and(fn () => $line->delete())->toThrow(LogicException::class);
});

it('enforces one live acceptance per service and one accepted decision per version', function () {
    ['proposal' => $proposal] = sourcingScenario(['catering']);
    $decision = proposalsAccepted($proposal);
    $line = AcceptedLine::query()->sole();

    $copy = fn (array $o = []) => DB::table('accepted_lines')->insert([...collect($line->getAttributes())->except(['id'])->all(), 'id' => (string) Str::ulid(), ...$o]);
    expect(foundationRefused(fn () => $copy()))->toBeTrue()
        ->and(foundationRefused(fn () => $copy(['released_at' => Carbon::now()])))->toBeFalse();

    $dup = fn (string $kind) => DB::table('customer_decisions')->insert([
        ...collect($decision->getAttributes())->except(['id'])->all(), 'id' => (string) Str::ulid(), 'kind' => $kind,
    ]);
    expect(foundationRefused(fn () => $dup('accepted')))->toBeTrue()
        ->and(foundationRefused(fn () => $dup('viewed')))->toBeFalse()
        ->and(foundationRefused(fn () => $dup('bogus')))->toBeTrue();
});

it('enforces maker-checker on pricing and proposal approval', function () {
    ['quotations' => $qs, 'proposal' => $proposal, 'executive' => $exec] = sourcingScenario(['catering']);
    $pricing = PricingDecision::query()->sole();
    $other = staffUser();

    expect(foundationRefused(fn () => DB::table('pricing_decisions')->where('id', $pricing->id)->update(['checker_id' => $exec->id])))->toBeTrue()
        ->and(foundationRefused(fn () => DB::table('pricing_decisions')->where('id', $pricing->id)->update(['checker_id' => $other->id])))->toBeFalse();
    // One active and one pending decision per quotation.
    $copy = fn (string $status) => DB::table('pricing_decisions')->insert([...collect($pricing->getAttributes())->except(['id'])->all(), 'id' => (string) Str::ulid(), 'status' => $status]);
    expect(foundationRefused(fn () => $copy('active')))->toBeTrue()
        ->and(foundationRefused(fn () => DB::transaction(function () use ($copy) {
            $copy('pending_approval');
            $copy('pending_approval');
        })))->toBeTrue()
        ->and(foundationRefused(fn () => $copy('replaced')))->toBeFalse();
    expect($pricing->approvedById())->toBe($exec->id);

    expect(foundationRefused(fn () => DB::table('proposals')->where('id', $proposal->id)->update(['approval_decided_by_id' => $exec->id])))->toBeTrue()
        ->and(foundationRefused(fn () => DB::table('proposals')->where('id', $proposal->id)->update(['approval_decided_by_id' => $other->id])))->toBeFalse();
    expect($qs['catering']->status->value)->toBe('approved');
});

it('enforces invitation and quotation uniqueness and checks', function () {
    $event = sourcingVerifiedEvent(['catering']);
    $sr = sourcingServiceRequest($event, 'catering');
    $partner = sourcingPartner('catering');
    $inv = sourcingInvitation($sr, $partner);

    expect(foundationRefused(fn () => sourcingInvitation($sr, $partner)))->toBeTrue();
    $inv->forceFill(['status' => InvitationStatus::Expired])->save();
    $again = sourcingInvitation($sr, $partner);
    expect($again->status)->toBe(InvitationStatus::Sent)
        ->and($again->version)->toBe(1)
        ->and(foundationRefused(fn () => DB::table('quotation_requests')->where('id', $again->id)->update(['status' => 'nope'])))->toBeTrue();

    $q = quotationsSubmitted($again);
    expect($q->reference)->toStartWith('QUO-')
        ->and($again->refresh()->status)->toBe(InvitationStatus::Quoted)
        ->and(foundationRefused(fn () => quotationsSubmitted($again)))->toBeTrue()
        ->and(foundationRefused(fn () => DB::table('quotations')->where('id', $q->id)->update(['approved_version' => 2])))->toBeTrue();
    $alt = quotationsSubmitted($again, null, ['alternative_of' => $q->id]);
    expect($alt->alternative_of)->toBe($q->id);
});

it('checks commission rule targets and feeds the resolver', function () {
    sourcingSeedCatalog();
    $insert = fn (array $row) => DB::table('commission_rules')->insert([
        'id' => (string) Str::ulid(), 'model' => 'percentage', 'rate_bp' => 1000, 'active' => true, 'effective_from' => '2026-01-01', 'version' => 1, ...$row,
    ]);
    expect(foundationRefused(fn () => $insert(['scope' => 'default', 'service_category_id' => 'catering'])))->toBeTrue()
        ->and(foundationRefused(fn () => $insert(['scope' => 'service_category'])))->toBeTrue()
        ->and(foundationRefused(fn () => $insert(['scope' => 'default', 'rate_bp' => 5001])))->toBeTrue()
        ->and(foundationRefused(fn () => $insert(['scope' => 'default', 'model' => 'fixed_fee', 'rate_bp' => null])))->toBeTrue();

    CommissionRule::query()->create(['scope' => 'default', 'model' => 'percentage', 'rate_bp' => 1200, 'effective_from' => '2026-01-01']);
    $cat = CommissionRule::query()->create(['scope' => 'service_category', 'service_category_id' => 'catering', 'model' => 'percentage', 'rate_bp' => 1000, 'effective_from' => '2026-01-01']);
    $rules = CommissionRule::query()->get()->map(fn (CommissionRule $r) => $r->toResolverRule())->values()->all();
    $r = CommissionResolver::resolve(1_000_000, new CommissionContext($rules, '2026-12-17', serviceCategoryId: 'catering'));
    expect($r->ruleId)->toBe($cat->id)->and($r->amount)->toBe(100_000);
    expect($cat->version)->toBe(1);
    $cat->update(['active' => false]);
    expect($cat->refresh()->version)->toBe(2);
});

it('registers the morph aliases, providers and config', function () {
    expect(Relation::getMorphedModel('quotation_request'))->toBe(QuotationRequest::class)
        ->and(Relation::getMorphedModel('quotation'))->toBe(Quotation::class)
        ->and(Relation::getMorphedModel('proposal'))->toBe(Proposal::class)
        ->and(Relation::getMorphedModel('customer_decision'))->toBe(CustomerDecision::class)
        ->and(Relation::getMorphedModel('commission_rule'))->toBe(CommissionRule::class);

    expect(config('catapp.sourcing'))->toBe([
        'quotation' => ['default_validity_days' => 30, 'default_deadline_hours' => 48],
        'invitation' => ['expiry_grace_hours' => 72],
        'proposal' => [
            'default_validity_days' => 14,
            'approval_threshold' => 50_000_000,
            'require_approval_for_overrides' => true,
            'payment_terms' => '30% advance to confirm the booking. Balance due 7 days before the event. Payments are verified manually by CatApp accounts.',
        ],
        'payments' => ['default_advance_bp' => 3000, 'advance_due_days' => 3],
    ]);
});

it('writes an allow-listed customer snapshot from the helpers', function () {
    ['proposal' => $proposal] = sourcingScenario(['catering', 'photography']);
    $row = $proposal->publishedVersion();
    $json = json_encode($row->customer_snapshot);
    foreach (['partnerPayable', 'commission', 'platformRevenue', 'marginBp', 'expectedRevenue', 'internalNotes', 'taxIncluded', 'quotationId', 'partnerId', 'publishedById'] as $key) {
        expect($json)->not->toContain("\"{$key}\"");
    }
    $pkg = $row->customer_snapshot['packages'][0];
    expect($pkg['lines'])->toHaveCount(2)
        ->and($pkg['lines'][0]['amount'])->toBe(10_584_000)
        ->and($pkg['optional'][0])->toMatchArray(['id' => 'line-1:o1', 'lineId' => 'line-1', 'priceWithTax' => 118_000])
        ->and($pkg['totals']['total'])->toBe(21_168_000)
        ->and($row->service_request_ids)->toHaveCount(2)
        ->and($proposal->reference)->toStartWith('PRP-');
});
