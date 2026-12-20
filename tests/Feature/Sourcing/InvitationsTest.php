<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Models\QuotationRequestFollowUp;
use App\Modules\Sourcing\Support\PartnerStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// ------------------------------------------------------------------ eligibility

it('lists eligible partners first, then by rating, with reasons and invitation flags', function () {
    $event = sourcingVerifiedEvent(['catering']);
    $sr = sourcingServiceRequest($event);
    $a = sourcingPartner('catering', 'Kochi', ['business_name' => 'A Caterers', 'rating_avg' => '4.5']);
    $b = sourcingPartner('catering', 'Kochi', ['business_name' => 'B Caterers', 'rating_avg' => '4.8']);
    $c = sourcingPartner('catering', 'Kochi', ['business_name' => 'C Caterers', 'verification_status' => VerificationStatus::Applied, 'account_status' => AccountStatus::Pending, 'rating_avg' => '5.0']);
    $d = sourcingPartner('catering', 'Thrissur', ['business_name' => 'D Caterers']);
    $e = sourcingPartner('catering', 'Kochi', ['business_name' => 'E Caterers', 'rating_avg' => '4.9']);
    sourcingPartner('photography', 'Kochi', ['business_name' => 'Lens Only']);
    PartnerAvailability::query()->create(['partner_id' => $e->id, 'date' => $event->dateString(), 'kind' => AvailabilityKind::Blocked]);
    sourcingInvitation($sr, $a);

    $rows = $this->actingAs($event->executive, 'staff')
        ->getJson("/api/v1/admin/service-requests/{$sr->id}/eligible-partners")
        ->assertOk()->json('data');

    expect(array_column($rows, 'businessName'))->toBe(['B Caterers', 'A Caterers', 'C Caterers', 'E Caterers', 'D Caterers']);
    expect($rows[1])->toMatchArray(['partnerId' => $a->id, 'eligible' => true, 'alreadyInvited' => true, 'rating' => 4.5, 'responseRate' => 0, 'bookingsOnDate' => 0, 'capacityOnDate' => 1, 'city' => 'Kochi'])
        ->and($rows[0]['alreadyInvited'])->toBeFalse()
        ->and($rows[0]['responseRate'])->toBeNull()
        ->and($rows[2]['reasons'])->toBe(['Not verified', 'Account pending'])
        ->and($rows[4]['reasons'])->toBe(['Does not cover Kochi'])
        ->and($rows[3]['reasons'])->toBe(['Blocked this date']);
});

it('hides eligibility of events the caller cannot see and needs quotations.request', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);

    $this->actingAs(sourcingExecutive('Other Exec'), 'staff')
        ->getJson("/api/v1/admin/service-requests/{$sr->id}/eligible-partners")
        ->assertNotFound()->assertJsonPath('message', 'Event not found.');
    $this->actingAs(staffUser(['partner_relations']), 'staff')
        ->getJson("/api/v1/admin/service-requests/{$sr->id}/eligible-partners")
        ->assertForbidden();
    $this->actingAs($event->executive, 'staff')
        ->getJson('/api/v1/admin/service-requests/'.Str::ulid().'/eligible-partners')
        ->assertNotFound()->assertJsonPath('message', 'Service request not found.');
});

// ------------------------------------------------------------------ send

it('sends quotation requests with every side effect', function () {
    $event = sourcingVerifiedEvent(['catering']);
    $exec = $event->executive;
    $sr = sourcingServiceRequest($event);
    app(AutoTasks::class)->open("request-quotes:{$sr->id}", 'Request quotations: Catering', eventId: $event->id);
    $ok = sourcingPartner('catering', 'Kochi', ['business_name' => 'Spice Route']);
    $far = sourcingPartner('catering', 'Thrissur', ['business_name' => 'Far Away']);
    $deadline = sourcingDeadline(30);

    $this->freezeSecond();
    sourcingSend($exec, $sr, [$far->id, $ok->id], $deadline)
        ->assertOk()
        ->assertExactJson(['data' => ['sent' => 2, 'skipped' => []]]);

    $invs = QuotationRequest::query()->where('service_request_id', $sr->id)->get()->keyBy('partner_id');
    expect($invs[$ok->id]->status)->toBe(InvitationStatus::Sent)
        ->and($invs[$ok->id]->matched_by)->toBe('auto_eligibility')
        ->and($invs[$ok->id]->manual_reasons)->toBe([])
        ->and($invs[$ok->id]->sent_by_id)->toBe($exec->id)
        ->and($invs[$ok->id]->requirement_version_seen)->toBe(1)
        ->and($invs[$ok->id]->deadline?->toIso8601ZuluString())->toBe($deadline)
        ->and($invs[$far->id]->matched_by)->toBe('manual')
        ->and($invs[$far->id]->manual_reasons)->toBe(['Does not cover Kochi']);

    $outbox = collect(eventsOutbox('quotation_request'))->where('dedupe_key', "invite:{$invs[$ok->id]->id}")->sole();
    expect($outbox->recipient_id)->toBe(sourcingPartnerUser($ok)->id)
        ->and($outbox->title)->toBe("Quotation request {$sr->reference}")
        ->and($outbox->body)->toBe("Catering · Kochi · {$event->dateString()}. Respond by ".substr($deadline, 0, 10).'.')
        ->and($outbox->link)->toBe("/partner/requests/{$invs[$ok->id]->id}");

    $activity = ActivityEntry::query()->where('subject_id', $invs[$far->id]->id)->sole();
    expect($activity->title)->toBe('Quotation requested from Far Away')
        ->and($activity->internal)->toBeTrue()
        ->and($activity->detail)->toBe('Catering · deadline '.Carbon::parse($deadline)->utc()->format('Y-m-d H:i').' · manual selection: Does not cover Kochi');
    expect(AuditLog::query()->where('action', 'partner.invited')->count())->toBe(2);
    expect(AuditLog::query()->where('action', 'partner.invited')->first()?->after)->toMatchArray(['deadline' => $deadline]);

    expect(Task::query()->where('auto_key', "request-quotes:{$sr->id}")->sole()->status)->toBe(TaskStatus::Done);
    $followUp = Task::query()->where('auto_key', "followup-partners:{$sr->id}")->sole();
    expect($followUp->title)->toBe('Follow up partner quotations: Catering')
        ->and($followUp->description)->toBe("{$sr->reference} — deadline ".substr($deadline, 0, 10))
        ->and($followUp->assignee_id)->toBe($exec->id)
        ->and($followUp->due_at->toIso8601ZuluString())->toBe(Carbon::now()->addHours(30)->toIso8601ZuluString());

    expect($sr->refresh()->quotation_deadline?->toIso8601ZuluString())->toBe($deadline)
        ->and($sr->status_internal)->toBe(ServiceRequestStatus::CollectingQuotations);
    $event = Event::query()->findOrFail($event->id);
    expect($event->status_internal)->toBe(EventStatus::CollectingQuotations)
        ->and($event->status_customer)->toBe('collecting_quotations');
});

it('skips hard-blocked and already-invited partners', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $invited = sourcingPartner('catering', 'Kochi', ['business_name' => 'Already']);
    $pending = sourcingPartner('catering', 'Kochi', ['business_name' => 'Pending Co', 'verification_status' => VerificationStatus::Applied, 'account_status' => AccountStatus::Pending]);
    $photo = sourcingPartner('photography', 'Kochi', ['business_name' => 'Lens']);
    $withdrawn = sourcingPartner('catering', 'Kochi', ['business_name' => 'Again']);
    sourcingInvitation($sr, $invited);
    sourcingInvitation($sr, $withdrawn, ['status' => InvitationStatus::WithdrawnByAdmin]);

    sourcingSend($event->executive, $sr, [$invited->id, $pending->id, $photo->id, $withdrawn->id])
        ->assertOk()
        ->assertJsonPath('data.sent', 1)
        ->assertJsonPath('data.skipped', ['Already: already invited', 'Pending Co: Not verified, Account pending', 'Lens: Does not offer this service']);
    expect(QuotationRequest::query()->where('partner_id', $withdrawn->id)->where('status', 'sent')->count())->toBe(1);
});

it('needs an idempotency key and replays the stored result', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner();

    $this->actingAs($event->executive, 'staff')
        ->postJson("/api/v1/admin/service-requests/{$sr->id}/invitations", ['partnerIds' => [$p->id], 'deadline' => sourcingDeadline()])
        ->assertStatus(400);

    $deadline = sourcingDeadline();
    sourcingSend($event->executive, $sr, [$p->id], $deadline, 'send-key-0001')->assertOk()->assertJsonPath('data.sent', 1);
    sourcingSend($event->executive, $sr, [$p->id], $deadline, 'send-key-0001')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data', ['sent' => 1, 'skipped' => []]);
    expect(QuotationRequest::query()->count())->toBe(1);
});

it('applies the send rules in order', function () {
    $event = sourcingVerifiedEvent(['catering', 'photography']);
    $exec = $event->executive;
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner();

    sourcingSend($exec, $sr, [])->assertStatus(422)
        ->assertJsonPath('message', 'Select at least one partner.')
        ->assertJsonPath('errors.partnerIds.0', 'Select at least one partner.');
    sourcingSend($exec, $sr, [$p->id], Carbon::now()->subMinute()->toIso8601ZuluString())->assertStatus(422)
        ->assertJsonPath('message', 'The quotation deadline must be in the future.')
        ->assertJsonPath('errors.deadline.0', 'In the past');
    sourcingSend($exec, $sr, [$p->id], '')->assertStatus(422)
        ->assertJsonPath('message', 'The quotation deadline must be in the future.');
    sourcingSend($exec, $sr, [(string) Str::ulid()])->assertStatus(422)->assertJsonStructure(['errors' => ['partnerIds']]);

    $event->forceFill(['requirements_verified_at' => null])->save();
    sourcingSend($exec, $sr, [$p->id])->assertStatus(409)
        ->assertJsonPath('message', 'Verify the requirements with the customer before requesting quotations.');

    $event->forceFill(['requirements_verified_at' => Carbon::now(), 'cancelled_at' => Carbon::now(), 'cancelled_by' => 'staff'])->save();
    sourcingSend($exec, $sr, [$p->id])->assertStatus(409)->assertJsonPath('message', 'Closed or cancelled events cannot be changed.');

    $photo = sourcingServiceRequest($event, 'photography');
    $photo->forceFill(['cancelled_at' => Carbon::now()])->save();
    sourcingSend($exec, $photo, [$p->id])->assertStatus(409)->assertJsonPath('message', 'This service was cancelled.');

    sourcingSend(sourcingExecutive('Someone Else'), $sr, [$p->id])->assertNotFound()->assertJsonPath('message', 'Event not found.');
    expect(QuotationRequest::query()->count())->toBe(0);
});

// ------------------------------------------------------------------ withdraw / follow-up / answer

it('withdraws an invitation, also once quoted, but not a declined one', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner('catering', 'Kochi', ['business_name' => 'Spice Route']);
    $quoted = sourcingInvitation($sr, $p, ['status' => InvitationStatus::Quoted]);
    $declined = sourcingInvitation($sr, sourcingPartner(), ['status' => InvitationStatus::Declined]);
    $this->actingAs($event->executive, 'staff');

    $this->postJson("/api/v1/admin/invitations/{$quoted->id}/withdraw", ['reason' => ' '])
        ->assertStatus(422)->assertJsonPath('message', 'A reason is required.');
    $this->postJson("/api/v1/admin/invitations/{$quoted->id}/withdraw", ['reason' => 'Customer chose another venue'])->assertNoContent();

    $quoted->refresh();
    expect($quoted->status)->toBe(InvitationStatus::WithdrawnByAdmin)
        ->and($quoted->withdrawn_reason)->toBe('Customer chose another venue');
    $outbox = collect(eventsOutbox('quotation_request'))->where('dedupe_key', "withdrawn:{$quoted->id}")->sole();
    expect($outbox->title)->toBe('Quotation request withdrawn')->and($outbox->body)->toBe('Customer chose another venue');
    expect(ActivityEntry::query()->where('subject_id', $quoted->id)->sole()->title)->toBe('Request withdrawn from Spice Route');
    $audit = AuditLog::query()->where('action', 'partner.invitation_withdrawn')->sole();
    expect($audit->entity_type)->toBe('quotation_requests')->and($audit->entity_label)->toBe($p->reference);

    $this->postJson("/api/v1/admin/invitations/{$declined->id}/withdraw", ['reason' => 'x'])
        ->assertStatus(409)->assertJsonPath('message', 'This quotation request cannot move from "declined" to "withdrawn by admin".');
    $this->postJson('/api/v1/admin/invitations/'.Str::ulid().'/withdraw', ['reason' => 'x'])
        ->assertNotFound()->assertJsonPath('message', 'Quotation request not found.');
    $this->actingAs(sourcingExecutive('Other'), 'staff')
        ->postJson("/api/v1/admin/invitations/{$declined->id}/withdraw", ['reason' => 'x'])
        ->assertNotFound()->assertJsonPath('message', 'Quotation request not found.');
});

it('follows up with the partner and refuses closed requests', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner('catering', 'Kochi', ['business_name' => 'Spice Route']);
    $inv = sourcingInvitation($sr, $p);
    $this->actingAs($event->executive, 'staff');

    $this->postJson("/api/v1/admin/invitations/{$inv->id}/follow-up", ['note' => ''])->assertNoContent();
    $this->postJson("/api/v1/admin/invitations/{$inv->id}/follow-up", ['note' => 'Please send today'])->assertNoContent();

    $rows = collect(eventsOutbox('quotation_request'))->whereIn('dedupe_key', ["followup:{$inv->id}:1", "followup:{$inv->id}:2"])->values();
    expect($rows->pluck('body')->all())->toBe(['CatApp is waiting for your quotation.', 'Please send today'])
        ->and($rows[0]->title)->toBe('Reminder: quotation request');
    expect(QuotationRequestFollowUp::query()->where('quotation_request_id', $inv->id)->count())->toBe(2)
        ->and($inv->refresh()->version)->toBe(3);
    expect(ActivityEntry::query()->where('subject_id', $inv->id)->where('title', 'Followed up with Spice Route')->count())->toBe(2);
    expect(AuditLog::query()->where('action', 'invitation.followed_up')->count())->toBe(2);

    $view = $this->getJson("/api/v1/admin/events/{$event->id}")->assertOk()->json('data.serviceRequests.0.invitations.0');
    expect($view['followUps'])->toHaveCount(2)
        ->and($view['followUps'][0])->toBe(['at' => $view['followUps'][0]['at'], 'byId' => $event->executive->id])
        ->and($view['followUps'][1]['note'])->toBe('Please send today');

    $inv->forceFill(['status' => InvitationStatus::Quoted])->save();
    $this->postJson("/api/v1/admin/invitations/{$inv->id}/follow-up", ['note' => 'x'])
        ->assertStatus(409)->assertJsonPath('message', 'This request is closed.');
});

it('answers an open partner question', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner();
    $inv = sourcingInvitation($sr, $p, ['status' => InvitationStatus::ClarificationRequested, 'clarification_question' => 'Veg only?']);
    app(AutoTasks::class)->open("partner-question:{$inv->id}", 'Answer question', eventId: $event->id);
    $this->actingAs($event->executive, 'staff');

    $this->postJson("/api/v1/admin/invitations/{$inv->id}/answer", ['answer' => ''])
        ->assertStatus(422)->assertJsonPath('message', 'Type your answer.');
    $this->postJson("/api/v1/admin/invitations/{$inv->id}/answer", ['answer' => 'Mixed menu'])->assertNoContent();

    $inv->refresh();
    expect($inv->status)->toBe(InvitationStatus::Viewed)->and($inv->clarification_answer)->toBe('Mixed menu');
    $audit = AuditLog::query()->where('action', 'invitation.answered')->sole();
    $outbox = collect(eventsOutbox('partner_response'))->sole();
    expect($outbox->title)->toBe('CatApp answered your question')
        ->and($outbox->body)->toBe('Mixed menu')
        ->and($outbox->dedupe_key)->toBe("answer:{$inv->id}:{$audit->id}");
    expect(Task::query()->where('auto_key', "partner-question:{$inv->id}")->sole()->status)->toBe(TaskStatus::Done);
    expect(ActivityEntry::query()->where('subject_id', $inv->id)->sole()->title)->toBe('Answered partner question');

    $this->postJson("/api/v1/admin/invitations/{$inv->id}/answer", ['answer' => 'Again'])
        ->assertStatus(409)->assertJsonPath('message', 'There is no open question from this partner.');
});

// ------------------------------------------------------------------ overdue list

it('lists overdue invitations the caller can see', function () {
    $mine = sourcingVerifiedEvent(['catering'], ['name' => 'Mine wedding']);
    $exec = $mine->executive;
    $other = sourcingVerifiedEvent(['catering'], ['name' => 'Other wedding']);
    $cancelled = sourcingVerifiedEvent(['catering'], ['executive' => $exec, 'name' => 'Gone wedding']);
    $p = sourcingPartner('catering', 'Kochi', ['business_name' => 'Spice Route']);
    $q = sourcingPartner('catering', 'Kochi', ['business_name' => 'Quick Bites']);

    $late = sourcingInvitation(sourcingServiceRequest($mine), $p, ['deadline' => Carbon::now()->subHours(5)]);
    $later = sourcingInvitation(sourcingServiceRequest($mine), $q, ['deadline' => Carbon::now()->subHours(10), 'status' => InvitationStatus::Accepted]);
    sourcingInvitation(sourcingServiceRequest($other), $p, ['deadline' => Carbon::now()->subHours(5)]);
    sourcingInvitation(sourcingServiceRequest($cancelled), $q, ['deadline' => Carbon::now()->subHours(5)]);
    $cancelled->forceFill(['cancelled_at' => Carbon::now(), 'cancelled_by' => 'staff'])->save();
    $notYet = sourcingVerifiedEvent(['catering'], ['executive' => $exec]);
    sourcingInvitation(sourcingServiceRequest($notYet), $p);
    sourcingInvitation(sourcingServiceRequest($notYet), $q, ['deadline' => Carbon::now()->subHours(2), 'status' => InvitationStatus::Quoted]);

    $res = $this->actingAs($exec, 'staff')->getJson('/api/v1/admin/quotation-requests/overdue')->assertOk();
    expect(array_column($res->json('data'), 'id'))->toBe([$later->id, $late->id])
        ->and($res->json('meta.total'))->toBe(2);
    expect($res->json('data.1'))->toMatchArray([
        'partnerName' => 'Spice Route', 'eventReference' => $mine->reference, 'eventName' => 'Mine wedding', 'serviceName' => 'Catering', 'status' => 'sent',
    ]);

    $this->getJson('/api/v1/admin/quotation-requests/overdue?search=quick')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/admin/quotation-requests/overdue?search=catering')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/admin/quotation-requests/overdue?sort=partnerName&dir=desc')->assertOk()->assertJsonPath('data.0.partnerName', 'Spice Route');

    $all = $this->actingAs(staffUser(['operations_manager']), 'staff')->getJson('/api/v1/admin/quotation-requests/overdue')->assertOk();
    expect($all->json('meta.total'))->toBe(3);
    $this->actingAs(staffUser(['partner_relations']), 'staff')->getJson('/api/v1/admin/quotation-requests/overdue')->assertOk()->assertJsonPath('meta.total', 3);
    $this->actingAs(partnersStaffWith(['partners.view']), 'staff')->getJson('/api/v1/admin/quotation-requests/overdue')->assertForbidden();
});

// ------------------------------------------------------------------ partner stats

it('computes partner stats from invitations and quotations', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $p = sourcingPartner('catering', 'Kochi', ['rating_avg' => '4.2']);
    $sent = Carbon::now()->subHours(10);
    $inv = sourcingInvitation($sr, $p, ['sent_at' => $sent, 'responded_at' => $sent->copy()->addHours(3)]);
    quotationsSubmitted($inv);
    $other = sourcingVerifiedEvent();
    sourcingInvitation(sourcingServiceRequest($other), $p, ['sent_at' => $sent, 'status' => InvitationStatus::Declined]);
    sourcingInvitation(sourcingServiceRequest(sourcingVerifiedEvent()), $p);
    sourcingInvitation(sourcingServiceRequest(sourcingVerifiedEvent()), $p, ['status' => InvitationStatus::WithdrawnByAdmin]);

    expect(PartnerStats::for($p->id))->toBe([
        'requests' => 3, 'quotes' => 1, 'responseRate' => 67, 'avgResponseHours' => 3.0, 'rating' => 4.2,
        'reviewCount' => $p->refresh()->rating_count, 'bookings' => 0, 'completed' => 0, 'cancelled' => 0, 'active' => 0,
    ]);
    expect(PartnerStats::for(sourcingPartner()->id))->toBe([
        'requests' => 0, 'quotes' => 0, 'responseRate' => null, 'avgResponseHours' => null, 'rating' => null,
        'reviewCount' => 0, 'bookings' => 0, 'completed' => 0, 'cancelled' => 0, 'active' => 0,
    ]);
    expect(DB::table('quotation_requests')->where('partner_id', $p->id)->count())->toBe(4);
});
