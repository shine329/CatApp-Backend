<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Partners\Domain\AvailabilityKind;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

// ------------------------------------------------------------------ expiry job

it('expires sent, viewed and accepted invitations 72 hours after the deadline', function () {
    $event = sourcingVerifiedEvent();
    $sr = sourcingServiceRequest($event);
    $make = fn (InvitationStatus $status, int $hoursAgo, string $name) => sourcingInvitation($sr, sourcingPartner('catering', 'Kochi', ['business_name' => $name]), [
        'status' => $status,
        'deadline' => Carbon::now()->subHours($hoursAgo),
    ]);
    $sent = $make(InvitationStatus::Sent, 73, 'Sent Co');
    $accepted = $make(InvitationStatus::Accepted, 80, 'Accepted Co');
    $viewedRecent = $make(InvitationStatus::Viewed, 71, 'Recent Co');
    $question = $make(InvitationStatus::ClarificationRequested, 100, 'Question Co');
    $quoted = $make(InvitationStatus::Quoted, 100, 'Quoted Co');

    $this->artisan('sourcing:expire-invitations')->expectsOutput('Expired 2 quotation request(s).')->assertSuccessful();

    expect($sent->refresh()->status)->toBe(InvitationStatus::Expired)
        ->and($accepted->refresh()->status)->toBe(InvitationStatus::Expired)
        ->and($viewedRecent->refresh()->status)->toBe(InvitationStatus::Viewed)
        ->and($question->refresh()->status)->toBe(InvitationStatus::ClarificationRequested)
        ->and($quoted->refresh()->status)->toBe(InvitationStatus::Quoted);
    $entry = ActivityEntry::query()->where('subject_id', $sent->id)->sole();
    expect($entry->title)->toBe('Quotation request expired: Sent Co')
        ->and($entry->actor_kind)->toBe('system')
        ->and($entry->internal)->toBeTrue();
    expect(AuditLog::query()->where('action', 'invitation.expired')->pluck('actor_type')->all())->toBe(['system', 'system']);

    $this->artisan('sourcing:expire-invitations')->expectsOutput('Expired 0 quotation request(s).');
});

it('schedules the invitation expiry every five minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (ScheduledEvent $e): bool => str_contains((string) $e->command, 'sourcing:expire-invitations'));
    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('*/5 * * * *')
        ->and($events->first()->timezone)->toBe('Asia/Kolkata');
});

// ------------------------------------------------------------------ availability (staff)

it('shows a partner calendar to staff with the range rules', function () {
    $p = sourcingPartner();
    $from = eventsDate(1);
    PartnerAvailability::query()->create(['partner_id' => $p->id, 'date' => eventsDate(5), 'kind' => AvailabilityKind::Blocked, 'note' => 'Family function']);
    PartnerAvailability::query()->create(['partner_id' => $p->id, 'date' => eventsDate(2), 'kind' => AvailabilityKind::Capacity, 'capacity' => 3]);
    PartnerAvailability::query()->create(['partner_id' => $p->id, 'date' => eventsDate(60), 'kind' => AvailabilityKind::Blocked]);
    PartnerAvailability::query()->create(['partner_id' => sourcingPartner()->id, 'date' => eventsDate(5), 'kind' => AvailabilityKind::Blocked]);
    $this->actingAs(staffUser(['customer_care']), 'staff');

    $rows = $this->getJson("/api/v1/admin/partners/{$p->id}/availability?from={$from}&to=".eventsDate(30))->assertOk()->json('data');
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['partnerId' => $p->id, 'date' => eventsDate(2), 'kind' => 'capacity', 'capacity' => 3])
        ->and($rows[1])->toMatchArray(['date' => eventsDate(5), 'kind' => 'blocked', 'note' => 'Family function'])
        ->and($rows[1])->not->toHaveKey('capacity');

    $this->getJson("/api/v1/admin/partners/{$p->id}/availability?to=".eventsDate(3))->assertStatus(422)->assertJsonStructure(['errors' => ['from']]);
    $this->getJson("/api/v1/admin/partners/{$p->id}/availability?from=".eventsDate(3)."&to={$from}")->assertStatus(422)->assertJsonStructure(['errors' => ['to']]);
    $this->getJson("/api/v1/admin/partners/{$p->id}/availability?from={$from}&to=".eventsDate(500))->assertStatus(422);
    $this->getJson('/api/v1/admin/partners/'.Str::ulid()."/availability?from={$from}&to={$from}")->assertNotFound()->assertJsonPath('message', 'Partner not found.');

    $this->actingAs(staffUser(['accounts']), 'staff')->getJson("/api/v1/admin/partners/{$p->id}/availability?from={$from}&to={$from}")->assertOk();
    $this->actingAs(partnersStaffWith(['quotations.review']), 'staff')->getJson("/api/v1/admin/partners/{$p->id}/availability?from={$from}&to={$from}")->assertForbidden();
});

// ------------------------------------------------------------------ availability (partner)

it('lets a partner read and change only their own calendar', function () {
    $p = sourcingPartner('catering', 'Kochi', ['daily_capacity' => 2]);
    $other = sourcingPartner();
    PartnerAvailability::query()->create(['partner_id' => $other->id, 'date' => eventsDate(5), 'kind' => AvailabilityKind::Blocked]);
    $this->actingAs(sourcingPartnerUser($p), 'partner');
    $day = eventsDate(5);

    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'blocked', 'note' => 'Holiday'])->assertNoContent();
    $this->putJson('/api/v1/partner/availability/'.eventsDate(6), ['kind' => 'capacity', 'capacity' => 4])->assertNoContent();
    $this->putJson('/api/v1/partner/availability/'.eventsDate(7), ['kind' => 'partial', 'note' => 'Evenings only'])->assertNoContent();

    $data = $this->getJson('/api/v1/partner/availability?from='.eventsDate(1).'&to='.eventsDate(10))->assertOk()->json('data');
    expect($data['dailyCapacity'])->toBe(2)
        ->and($data['bookings'])->toBe([])
        ->and(array_column($data['marks'], 'kind'))->toBe(['blocked', 'capacity', 'partial'])
        ->and(array_unique(array_column($data['marks'], 'partnerId')))->toBe([$p->id]);

    // Replace, then clear.
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'partial', 'note' => 'Morning only'])->assertNoContent();
    expect(PartnerAvailability::query()->where('partner_id', $p->id)->whereDate('date', $day)->sole()->kind)->toBe(AvailabilityKind::Partial);
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'available'])->assertNoContent();
    expect(PartnerAvailability::query()->where('partner_id', $p->id)->whereDate('date', $day)->exists())->toBeFalse()
        ->and(PartnerAvailability::query()->where('partner_id', $other->id)->count())->toBe(1);

    $audit = AuditLog::query()->where('action', 'partner.availability_changed')->orderBy('created_at')->orderBy('id')->get();
    expect($audit)->toHaveCount(5)
        ->and($audit[0]->entity_id)->toBe($p->id)
        ->and($audit[0]->after)->toBe(['date' => $day, 'kind' => 'blocked', 'note' => 'Holiday', 'capacity' => null]);

    $this->putJson('/api/v1/partner/availability/'.Carbon::now('Asia/Kolkata')->subDay()->toDateString(), ['kind' => 'blocked'])
        ->assertStatus(422)->assertJsonPath('message', 'Choose today or a later date.');
    $this->putJson('/api/v1/partner/availability/not-a-date', ['kind' => 'blocked'])->assertStatus(422);
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'holiday'])->assertStatus(422)->assertJsonStructure(['errors' => ['kind']]);
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'capacity', 'capacity' => 51])->assertStatus(422)->assertJsonStructure(['errors' => ['capacity']]);
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'capacity'])->assertStatus(422);
    $this->putJson("/api/v1/partner/availability/{$day}", ['kind' => 'blocked', 'note' => str_repeat('x', 501)])->assertStatus(422);
    $this->getJson('/api/v1/partner/availability?from='.eventsDate(1))->assertStatus(422);
});

it('keeps staff out of the partner calendar endpoints', function () {
    $this->actingAs(staffUser(), 'staff')->getJson('/api/v1/partner/availability?from='.eventsDate(1).'&to='.eventsDate(2))->assertUnauthorized();
});
