<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Quotations\Actions\SupersedeCompetingQuotations;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\QuotationReview;
use App\Modules\Quotations\Support\QuotationSummaries;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** WP-B quotation expiry job, supersede on acceptance and the frozen read stubs (M2 spec § 4.4, § 7.5, § 11.2). */
function wpbExpiredContent(): array
{
    return quotationsContent(['validUntil' => Carbon::now('Asia/Kolkata')->subDay()->toDateString()]);
}

it('expires quotations whose latest version is no longer valid', function () {
    $s = quotationsWpScene();
    $expired = quotationsSubmitted($s['inv'], wpbExpiredContent());
    app(AutoTasks::class)->open("review-quote:{$expired->id}", 'Review');
    $p2 = sourcingPartner('catering');
    $valid = quotationsSubmitted(sourcingInvitation($s['sr'], $p2));
    $p3 = sourcingPartner('catering');
    $rejected = quotationsSubmitted(sourcingInvitation($s['sr'], $p3), wpbExpiredContent(), ['status' => QuotationStatus::Rejected]);

    $this->artisan('quotations:expire')->assertSuccessful()->expectsOutputToContain('Expired 1 quotations.');

    expect($expired->refresh()->status)->toBe(QuotationStatus::Expired)
        ->and($valid->refresh()->status)->toBe(QuotationStatus::Submitted)
        ->and($rejected->refresh()->status)->toBe(QuotationStatus::Rejected);
    $log = QuotationReview::query()->where('quotation_id', $expired->id)->where('action', 'expired')->sole();
    expect($log->by_type)->toBe('system')
        ->and($log->by_name)->toBe('CatApp system')
        ->and($log->note)->toBe('Validity ended '.Carbon::now('Asia/Kolkata')->subDay()->toDateString())
        ->and(quotationsWpTask("review-quote:{$expired->id}")->status)->toBe('done');
    $audit = AuditLog::query()->where('action', 'quotation.expired')->sole();
    expect($audit->actor_type)->toBe('system')->and($audit->entity_label)->toBe($expired->reference);

    // Running again changes nothing.
    $this->artisan('quotations:expire')->assertSuccessful()->expectsOutputToContain('Expired 0 quotations.');
});

it('does not expire a quotation inside a live acceptance', function () {
    $scenario = sourcingScenario();
    $q = $scenario['quotations']['catering'];
    proposalsAccepted($scenario['proposal']);
    Carbon::setTestNow(Carbon::now()->addDays(40));

    $this->artisan('quotations:expire')->assertSuccessful();
    expect($q->refresh()->status)->toBe(QuotationStatus::Approved);
    Carbon::setTestNow();
});

it('is scheduled daily at 00:10 IST', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'quotations:expire'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('10 0 * * *')
        ->and($event->timezone)->toBe('Asia/Kolkata');
});

it('supersedes competing open quotations and tells their partners', function () {
    $s = quotationsWpScene();
    $keep = quotationsApproved($s['inv']);
    $p2 = sourcingPartner('catering');
    $other = quotationsSubmitted(sourcingInvitation($s['sr'], $p2));
    app(AutoTasks::class)->open("review-quote:{$other->id}", 'Review');
    $p3 = sourcingPartner('catering');
    $withdrawn = quotationsSubmitted(sourcingInvitation($s['sr'], $p3), null, ['status' => QuotationStatus::Withdrawn]);

    DB::transaction(fn () => SupersedeCompetingQuotations::handle($s['sr']->id, $keep->id));

    expect($keep->refresh()->status)->toBe(QuotationStatus::Approved)
        ->and($other->refresh()->status)->toBe(QuotationStatus::Superseded)
        ->and($withdrawn->refresh()->status)->toBe(QuotationStatus::Withdrawn)
        ->and(QuotationReview::query()->where('quotation_id', $other->id)->where('action', 'superseded')->value('note'))
        ->toBe('Closed: the customer booked this service with another option.')
        ->and(quotationsWpTask("review-quote:{$other->id}")->completion_note)->toBe('Service booked with another option');
    $out = quotationsWpOutbox('quotation_closed');
    expect($out)->toHaveCount(1)
        ->and($out[0]->recipient_id)->toBe(sourcingPartnerUser($p2)->id)
        ->and($out[0]->title)->toBe("Quotation closed: {$other->reference}")
        ->and($out[0]->body)->toBe('The customer went ahead with another option for this service. Thank you for quoting.')
        ->and($out[0]->body)->not->toContain($s['partner']->business_name);
    expect(AuditLog::query()->where('action', 'quotation.superseded')->sole()->actor_type)->toBe('system');
});

it('records supersede as the system even inside a signed-in request', function () {
    $s = quotationsWpScene();
    $keep = quotationsApproved($s['inv']);
    $other = quotationsSubmitted(sourcingInvitation($s['sr'], sourcingPartner('catering')));
    $this->actingAs(staffUser(), 'staff');

    SupersedeCompetingQuotations::handle($s['sr']->id, $keep->id);
    expect(AuditLog::query()->where('action', 'quotation.superseded')->where('entity_id', $other->id)->sole()->actor_id)->toBeNull();
});

it('builds summaries for the event workspace and counts per service request', function () {
    $s = quotationsWpScene();
    $q = quotationsApproved($s['inv']);
    // A draft-only quotation is never listed.
    $p2 = sourcingPartner('catering');
    $inv2 = sourcingInvitation($s['sr'], $p2);
    $this->actingAs(sourcingPartnerUser($p2), 'partner')->postJson("/api/v1/partner/requests/{$inv2->id}/quotations", quotationsContent())->assertCreated();

    $list = QuotationSummaries::forEvent($s['event']->id);
    expect($list)->toHaveCount(1)
        ->and($list[0])->toMatchArray([
            'id' => $q->id, 'reference' => $q->reference, 'partnerName' => $s['partner']->business_name, 'serviceName' => 'Catering',
            'status' => 'approved', 'packageName' => 'Classic sadya', 'latestVersion' => 1, 'approvedVersion' => 1, 'total' => 9_450_000,
            'customerPrice' => 10_584_000, 'complimentaryCount' => 0, 'optionalCount' => 1,
        ])
        ->and(QuotationSummaries::countsByServiceRequest($s['event']->id))->toBe([$s['sr']->id => 1])
        ->and(QuotationSummaries::one($q))->toBe($list[0]);
});
