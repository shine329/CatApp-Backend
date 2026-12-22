<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\BackfillBookings;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// ------------------------------------------------------------------ cancellations

it('withdraws open invitations silently when staff cancel the event', function () {
    $event = sourcingVerifiedEvent(['catering', 'photography']);
    $sr = sourcingServiceRequest($event);
    $open = [
        sourcingInvitation($sr, sourcingPartner()),
        sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Viewed]),
        sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Accepted]),
        sourcingInvitation(sourcingServiceRequest($event, 'photography'), sourcingPartner('photography'), ['status' => InvitationStatus::ClarificationRequested]),
    ];
    $quoted = sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Quoted]);

    $this->actingAs(staffUser(['operations_manager']), 'staff')
        ->postJson("/api/v1/admin/events/{$event->id}/cancel", ['reason' => 'Wedding postponed'])
        ->assertNoContent();

    foreach ($open as $inv) {
        expect($inv->refresh()->status)->toBe(InvitationStatus::WithdrawnByAdmin)
            ->and($inv->withdrawn_reason)->toBe('Wedding postponed');
    }
    expect($quoted->refresh()->status)->toBe(InvitationStatus::Quoted)
        ->and(eventsOutbox('quotation_request'))->toBe([])
        ->and(Event::query()->findOrFail($event->id)->status_internal)->toBe(EventStatus::Cancelled);
});

it('lets an event with an accepted proposal be cancelled (acceptances are released, not blocking)', function () {
    $app = sourcingAppCustomer();
    ['event' => $event, 'proposal' => $proposal] = sourcingScenario(['catering'], true, ['customer' => $app['customer']]);
    // M2-style acceptance rows only (no M3 booking): nothing blocks the cancellation.
    proposalsAccepted($proposal);

    eventsApp($app['token'], 'POST', "/events/{$event->id}/cancellation-request", ['reason' => 'Plans changed'])->assertNoContent();
    expect(Event::query()->findOrFail($event->id)->cancelled_at)->not->toBeNull()
        ->and(DB::table('accepted_lines')->whereNull('released_at')->count())->toBe(0);
});

it('withdraws and notifies invited partners when a service is cancelled', function () {
    $event = sourcingVerifiedEvent(['catering', 'photography']);
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner();
    $inv = sourcingInvitation($sr, $p);
    $declined = sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Declined]);
    $photo = sourcingInvitation(sourcingServiceRequest($event, 'photography'), sourcingPartner('photography'));
    app(AutoTasks::class)->open("followup-partners:{$sr->id}", 'Follow up', eventId: $event->id, related: ['type' => 'service_request', 'id' => $sr->id, 'label' => $sr->reference]);

    $this->actingAs($event->executive, 'staff')
        ->postJson("/api/v1/admin/service-requests/{$sr->id}/cancel", ['reason' => 'Customer arranges food'])
        ->assertNoContent();

    expect($inv->refresh()->status)->toBe(InvitationStatus::WithdrawnByAdmin)
        ->and($declined->refresh()->status)->toBe(InvitationStatus::Declined)
        ->and($photo->refresh()->status)->toBe(InvitationStatus::Sent);
    $row = collect(eventsOutbox('quotation_request'))->sole();
    expect($row->recipient_id)->toBe(sourcingPartnerUser($p)->id)
        ->and($row->title)->toBe("Request withdrawn: {$sr->reference}")
        ->and($row->body)->toBe('The customer no longer needs this service.')
        ->and($row->link)->toBe("/partner/requests/{$inv->id}")
        ->and($row->dedupe_key)->toBe("withdrawn:{$inv->id}");
    expect(Task::query()->where('auto_key', "followup-partners:{$sr->id}")->sole()->status)->toBe(TaskStatus::Cancelled);
});

// ------------------------------------------------------------------ requirement changes

it('tells invited partners about material requirement changes only', function () {
    $event = sourcingVerifiedEvent(['catering']);
    $sr = sourcingServiceRequest($event);
    $quotedPartner = sourcingPartner();
    $secondUser = partnersUserFor($quotedPartner);
    $sent = sourcingInvitation($sr, sourcingPartner());
    $quoted = sourcingInvitation($sr, $quotedPartner, ['status' => InvitationStatus::Quoted]);
    sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Declined]);
    sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::WithdrawnByAdmin]);
    $this->actingAs($event->executive, 'staff');

    $this->putJson("/api/v1/admin/service-requests/{$sr->id}/requirements", ['answers' => eventsCateringAnswers(['guests' => 220]), 'reason' => 'Typo fixed'])->assertNoContent();
    expect(eventsOutbox('quotation_request'))->toBe([]);

    $this->putJson("/api/v1/admin/service-requests/{$sr->id}/requirements", ['answers' => eventsCateringAnswers(['guests' => 400]), 'reason' => 'Guest count doubled', 'material' => true])->assertNoContent();
    $rows = collect(eventsOutbox('quotation_request'));
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('recipient_id')->sort()->values()->all())->toBe(collect([sourcingPartnerUser($sent->partner)->id, sourcingPartnerUser($quotedPartner)->id, $secondUser->id])->sort()->values()->all())
        ->and($rows->first()->title)->toBe("Requirements changed: {$sr->reference}")
        ->and($rows->first()->body)->toBe('Guest count doubled. Please review and revise your quotation if needed.');
    $row = $rows->firstWhere('recipient_id', $secondUser->id);
    expect($row->dedupe_key)->toBe("req-change:{$sr->id}:3:{$secondUser->id}")
        ->and($row->link)->toBe("/partner/requests/{$quoted->id}");

    // The views flag the newer revision for live invitations.
    $views = $this->getJson("/api/v1/admin/events/{$event->id}")->assertOk()->json('data.serviceRequests.0.invitations');
    $flags = collect($views)->pluck('requirementsChanged', 'status')->all();
    expect($flags)->toBe(['sent' => true, 'quoted' => true, 'declined' => false, 'withdrawn_by_admin' => false]);

    // Event edits with material keys notify too.
    $version = Event::query()->findOrFail($event->id)->version;
    $this->patchJson("/api/v1/admin/events/{$event->id}", ['guestCount' => 300], ['If-Unmodified-Since-Version' => (string) $version])->assertOk();
    $latest = collect(eventsOutbox('quotation_request'))->filter(fn ($r) => str_starts_with($r->dedupe_key, "req-change:{$sr->id}:4:"));
    expect($latest)->toHaveCount(3)
        ->and($latest->first()->body)->toBe('Event details changed: guestCount. Please review and revise your quotation if needed.');
});

// ------------------------------------------------------------------ console views & lists

it('shows invitations, quotation progress and quotation state in the console lists', function () {
    $event = sourcingVerifiedEvent(['catering'], ['name' => 'Sourced wedding']);
    $sr = sourcingServiceRequest($event);
    $approvedPartner = sourcingPartner('catering', 'Kochi', ['business_name' => 'Approved Co']);
    $approved = quotationsApproved(sourcingInvitation($sr, $approvedPartner));
    quotationsSubmitted(sourcingInvitation($sr, sourcingPartner()));
    sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::WithdrawnByAdmin]);
    $plain = sourcingVerifiedEvent(['catering'], ['name' => 'Plain wedding']);
    $this->actingAs(staffUser(['operations_manager']), 'staff');

    $rows = collect($this->getJson('/api/v1/admin/events?per_page=50')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$event->id]['quotationProgress'])->toBe(['requested' => 2, 'received' => 2, 'approved' => 1])
        ->and($rows[$plain->id]['quotationProgress'])->toBe(['requested' => 0, 'received' => 0, 'approved' => 0]);

    $ids = fn (string $state): array => array_column($this->getJson("/api/v1/admin/events?quotationState={$state}")->assertOk()->json('data'), 'id');
    expect($ids('approved'))->toBe([$event->id])
        ->and($ids('none'))->toBe([$plain->id]);

    $view = $this->getJson("/api/v1/admin/events/{$event->id}")->assertOk()->json('data.serviceRequests.0.invitations.0');
    expect($view)->toMatchArray([
        'serviceRequestId' => $sr->id, 'eventId' => $event->id, 'partnerId' => $approvedPartner->id, 'status' => 'quoted',
        'partnerName' => 'Approved Co', 'partnerCity' => 'Kochi', 'quotationId' => $approved->id, 'quotationStatus' => QuotationStatus::Approved->value,
        'requirementVersionSeen' => 1, 'matchedBy' => 'auto_eligibility', 'followUps' => [], 'requirementsChanged' => false,
    ])->and($view)->toHaveKeys(['sentAt', 'sentById', 'deadline', 'respondedAt', 'version'])
        ->and($view)->not->toHaveKeys(['declineReason', 'clarificationQuestion', 'viewedAt']);
});

it('counts, filters and sorts service requests by overdue invitations', function () {
    $event = sourcingVerifiedEvent(['catering', 'photography']);
    $catering = sourcingServiceRequest($event);
    $photo = sourcingServiceRequest($event, 'photography');
    sourcingInvitation($catering, sourcingPartner(), ['deadline' => Carbon::now()->subHour()]);
    sourcingInvitation($catering, sourcingPartner(), ['deadline' => Carbon::now()->subHour(), 'status' => InvitationStatus::ClarificationRequested]);
    sourcingInvitation($catering, sourcingPartner(), ['deadline' => Carbon::now()->subHour(), 'status' => InvitationStatus::Quoted]);
    sourcingInvitation($photo, sourcingPartner('photography'));
    $this->actingAs($event->executive, 'staff');

    $rows = collect($this->getJson('/api/v1/admin/service-requests')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$catering->id]['overdueInvitations'])->toBe(2)
        ->and($rows[$photo->id]['overdueInvitations'])->toBe(0)
        ->and($rows[$catering->id]['invitations'])->toHaveCount(3);

    $this->getJson('/api/v1/admin/service-requests?overdueInvitations=true')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $catering->id);
    $this->getJson('/api/v1/admin/service-requests?sort=overdueInvitations&dir=desc')->assertOk()->assertJsonPath('data.0.id', $catering->id);
    $this->getJson('/api/v1/admin/service-requests?sort=overdueInvitations&dir=asc')->assertOk()->assertJsonPath('data.0.id', $photo->id);
});

it('reports collecting quotations to the console and the app', function () {
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering'], ['customer' => $app['customer']]);
    $sr = sourcingServiceRequest($event);

    sourcingSend($event->executive, $sr, [sourcingPartner()->id])->assertOk();

    expect(Event::query()->findOrFail($event->id)->status_internal)->toBe(EventStatus::CollectingQuotations);
    eventsApp($app['token'], 'GET', "/events/{$event->id}")->assertOk()->assertJsonPath('data.status', 'collecting_quotations');
    $summary = collect(eventsApp($app['token'], 'GET', '/events')->assertOk()->json('data'))->firstWhere('event.id', $event->id);
    expect($summary['serviceRequests'][0])->toMatchArray(['status' => 'awaiting_quotations', 'acceptedQuotationId' => null, 'acceptedProposalId' => null, 'statusMessage' => null])
        ->and($summary['availableQuotationCount'])->toBe(0)
        ->and($summary['pendingActions'])->toBe([]);
});

// ------------------------------------------------------------------ files

it('lets a partner read service-request files only while invited', function () {
    partnersFakeStorage();
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $invited = sourcingPartner();
    $stranger = sourcingPartner();
    $withdrawn = sourcingPartner();
    sourcingInvitation($sr, $invited, ['status' => InvitationStatus::Quoted]);
    sourcingInvitation($sr, $withdrawn, ['status' => InvitationStatus::WithdrawnByAdmin]);
    $files = [];
    foreach (['partner', 'shared', 'customer', 'internal'] as $visibility) {
        $files[$visibility] = partnersAttachment('event_attachment', null, $visibility);
        DB::table('service_request_attachments')->insert(['service_request_id' => $sr->id, 'attachment_id' => $files[$visibility]->id]);
    }

    $this->actingAs(sourcingPartnerUser($invited), 'partner');
    foreach (['partner', 'shared', 'customer'] as $visibility) {
        $this->get("/api/v1/partner/files/{$files[$visibility]->id}")->assertRedirect();
    }
    $this->getJson("/api/v1/partner/files/{$files['internal']->id}")->assertNotFound();

    $this->actingAs(sourcingPartnerUser($stranger), 'partner')->getJson("/api/v1/partner/files/{$files['partner']->id}")->assertNotFound();
    $this->actingAs(sourcingPartnerUser($withdrawn), 'partner')->getJson("/api/v1/partner/files/{$files['partner']->id}")->assertNotFound();
    expect(QuotationRequest::query()->count())->toBe(2);
});

// ------------------------------------------------------------------ app offers (through the Proposals stubs)

it('shows respondable options, the accepted proposal and releases it when the service is cancelled', function () {
    $app = sourcingAppCustomer();
    ['event' => $event, 'proposal' => $proposal] = sourcingScenario(['catering'], true, ['customer' => $app['customer']]);
    $sr = sourcingServiceRequest($event);

    $summary = collect(eventsApp($app['token'], 'GET', '/events')->assertOk()->json('data'))->firstWhere('event.id', $event->id);
    expect($summary['serviceRequests'][0]['status'])->toBe('quotations_available')
        // M3b: the approved quotation is also customer-visible (1 package + 1 quotation).
        ->and($summary['availableQuotationCount'])->toBe(2)
        ->and($summary['pendingActions'])->toBe(['Review 1 option', 'Compare 1 quotation for Catering']);

    proposalsAccepted($proposal);
    app(BackfillBookings::class)->run();
    $title = $proposal->publishedVersion()?->customer_snapshot['title'];
    $srs = eventsApp($app['token'], 'GET', "/events/{$event->id}/service-requests")->assertOk()->json('data');
    expect($srs[0])->toMatchArray([
        'status' => 'accepted_pending_confirmation',
        'acceptedProposalId' => $proposal->id,
        'acceptedQuotationId' => null,
        'bookingId' => Booking::query()->sole()->id,
        'statusMessage' => "Accepted in {$title} – awaiting confirmation.",
    ]);

    // M3: a live booking blocks the service cancellation; a cancelled one releases the line.
    $this->actingAs($event->executive, 'staff')
        ->postJson("/api/v1/admin/service-requests/{$sr->id}/cancel", ['reason' => 'Customer arranges food'])
        ->assertStatus(409);
    bookingsAt(Booking::query()->sole(), BookingStatus::Cancelled);

    $this->actingAs($event->executive, 'staff')
        ->postJson("/api/v1/admin/service-requests/{$sr->id}/cancel", ['reason' => 'Customer arranges food'])
        ->assertNoContent();
    $line = DB::table('accepted_lines')->where('service_request_id', $sr->id)->sole();
    expect($line->released_at)->not->toBeNull()
        ->and($line->released_reason)->toBe('Service cancelled');
});
