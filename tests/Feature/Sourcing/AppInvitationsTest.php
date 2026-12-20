<?php

declare(strict_types=1);

use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Sourcing\Actions\InvitePartnersFromApp;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** @param  list<string>  $partnerIds */
function appInvite(string $token, string $serviceRequestId, array $partnerIds, ?string $key = null): TestResponse
{
    return eventsApp($token, 'POST', "/service-requests/{$serviceRequestId}/invitations", ['partnerIds' => $partnerIds], proposalsTKey($key));
}

/** @return array{token: string, event: Event, sr: ServiceRequest} */
function appInviteSetup(array $options = []): array
{
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering', 'photography'], ['customer' => $app['customer'], ...$options]);

    return ['token' => $app['token'], 'event' => $event, 'sr' => sourcingServiceRequest($event)];
}

it('lets the event owner invite partners, with every side effect', function () {
    ['token' => $token, 'event' => $event, 'sr' => $sr] = appInviteSetup();
    $near = sourcingPartner('catering', 'Kochi', ['business_name' => 'Spice Route']);
    $far = sourcingPartner('catering', 'Thrissur', ['business_name' => 'Far Away']);

    $this->freezeSecond();
    appInvite($token, $sr->id, [$near->id, $far->id])
        ->assertOk()
        ->assertExactJson(['data' => ['sent' => 2, 'skipped' => []]]);

    $invs = QuotationRequest::query()->where('service_request_id', $sr->id)->get()->keyBy('partner_id');
    $due = Carbon::now()->addHours(InvitePartnersFromApp::DEADLINE_HOURS)->toIso8601ZuluString();
    expect($invs[$near->id]->status)->toBe(InvitationStatus::Sent)
        ->and($invs[$near->id]->sent_by_id)->toBeNull()
        ->and($invs[$near->id]->invited_by_customer_id)->toBe($event->customer_id)
        ->and($invs[$near->id]->matched_by)->toBe(QuotationRequest::MATCHED_AUTO)
        ->and($invs[$near->id]->deadline?->toIso8601ZuluString())->toBe($due)
        ->and($invs[$far->id]->matched_by)->toBe(QuotationRequest::MATCHED_MANUAL);

    // The partner hears about it like a staff invitation.
    $outbox = collect(eventsOutbox('quotation_request'))->where('dedupe_key', "invite:{$invs[$near->id]->id}")->sole();
    expect($outbox->recipient_id)->toBe(sourcingPartnerUser($near)->id)
        ->and($outbox->link)->toBe("/partner/requests/{$invs[$near->id]->id}");

    // The executive is told, and the customer sees the activity.
    $exec = collect(eventsOutbox('quotation_request'))->where('recipient_id', $event->assigned_executive_id)->sole();
    expect($exec->title)->toBe('Customer invited partners for Catering')
        ->and($exec->body)->toContain('Spice Route, Far Away');
    $activity = ActivityEntry::query()->where('event_id', $event->id)->where('subject_id', $invs[$near->id]->id)->sole();
    expect($activity->internal)->toBeFalse()
        ->and($activity->title)->toBe('Quotation requested from Spice Route');

    // The service list shows the invited partners.
    $list = eventsApp($token, 'GET', "/events/{$event->id}/service-requests")->assertOk()->json('data');
    $row = collect($list)->firstWhere('id', $sr->id);
    expect($row['invitations'])->toHaveCount(2)
        ->and($row['invitations'][0])->toMatchArray(['partnerId' => $near->id, 'partnerName' => 'Spice Route', 'status' => 'invited', 'invitedByYou' => true])
        ->and(collect($list)->firstWhere('serviceCategoryId', 'photography')['invitations'])->toBe([]);
});

it('shows staff invitations and partner progress to the customer', function () {
    ['token' => $token, 'event' => $event, 'sr' => $sr] = appInviteSetup();
    $quoted = sourcingPartner('catering', 'Kochi', ['business_name' => 'Quoted Co']);
    $declined = sourcingPartner('catering', 'Kochi', ['business_name' => 'Declined Co']);
    $withdrawn = sourcingPartner('catering', 'Kochi', ['business_name' => 'Withdrawn Co']);
    sourcingInvitation($sr, $quoted, ['status' => InvitationStatus::Quoted]);
    sourcingInvitation($sr, $declined, ['status' => InvitationStatus::Declined, 'sent_at' => Carbon::now()->addSecond()]);
    sourcingInvitation($sr, $withdrawn, ['status' => InvitationStatus::WithdrawnByAdmin]);

    $row = collect(eventsApp($token, 'GET', "/events/{$event->id}/service-requests")->json('data'))->firstWhere('id', $sr->id);

    expect(array_column($row['invitations'], 'status'))->toBe(['quoted', 'declined'])
        ->and(array_column($row['invitations'], 'invitedByYou'))->toBe([false, false]);
});

it('skips partners that cannot be invited or are already invited', function () {
    ['token' => $token, 'sr' => $sr] = appInviteSetup();
    $ok = sourcingPartner('catering', 'Kochi', ['business_name' => 'Good Food']);
    $already = sourcingPartner('catering', 'Kochi', ['business_name' => 'Already']);
    $pending = sourcingPartner('catering', 'Kochi', ['business_name' => 'Pending', 'verification_status' => VerificationStatus::Applied, 'account_status' => AccountStatus::Pending]);
    $lens = sourcingPartner('photography', 'Kochi', ['business_name' => 'Lens Only']);
    sourcingInvitation($sr, $already);

    appInvite($token, $sr->id, [$ok->id, $already->id, $pending->id, $lens->id])
        ->assertOk()
        ->assertJsonPath('data.sent', 1)
        ->assertJsonPath('data.skipped', [
            'Already: already invited',
            'Pending: not available for Catering',
            'Lens Only: not available for Catering',
        ]);
});

it('caps open customer invitations per service', function () {
    ['token' => $token, 'sr' => $sr] = appInviteSetup();
    $ids = [];
    for ($i = 1; $i <= InvitePartnersFromApp::MAX_OPEN; $i++) {
        $ids[] = sourcingPartner('catering', 'Kochi', ['business_name' => "Caterer {$i}"])->id;
    }
    appInvite($token, $sr->id, $ids)->assertOk()->assertJsonPath('data.sent', InvitePartnersFromApp::MAX_OPEN);

    $extra = sourcingPartner('catering', 'Kochi', ['business_name' => 'One More']);
    appInvite($token, $sr->id, [$extra->id])
        ->assertOk()
        ->assertJsonPath('data.sent', 0)
        ->assertJsonPath('data.skipped.0', 'One More: you can have up to 5 open invitations per service');

    appInvite($token, $sr->id, [...$ids, $extra->id])->assertUnprocessable();
});

it('validates the request and hides other customers\' services', function () {
    ['token' => $token, 'sr' => $sr] = appInviteSetup();
    $partner = sourcingPartner('catering');

    appInvite($token, $sr->id, [])->assertUnprocessable()->assertJsonPath('message', InvitePartnersFromApp::NO_PARTNERS);
    appInvite($token, $sr->id, [(string) Str::ulid()])->assertUnprocessable();
    appInvite($token, (string) Str::ulid(), [$partner->id])->assertNotFound()->assertJsonPath('message', InvitePartnersFromApp::NOT_FOUND);
    eventsApp($token, 'POST', "/service-requests/{$sr->id}/invitations", ['partnerIds' => [$partner->id]])->assertStatus(400);

    $stranger = customerSignIn('9876500999')['token'];
    appInvite($stranger, $sr->id, [$partner->id])->assertNotFound()->assertJsonPath('message', 'Event not found.');
    expect(QuotationRequest::query()->count())->toBe(0);
});

it('works before staff verify the requirements, but not on closed events', function () {
    ['token' => $token, 'event' => $event, 'sr' => $sr] = appInviteSetup();
    $partner = sourcingPartner('catering');
    Event::query()->whereKey($event->id)->update(['requirements_verified_at' => null]);

    appInvite($token, $sr->id, [$partner->id])->assertOk()->assertJsonPath('data.sent', 1);

    Event::query()->whereKey($event->id)->update(['cancelled_at' => Carbon::now()]);
    $other = sourcingPartner('catering', 'Kochi', ['business_name' => 'Other']);
    appInvite($token, $sr->id, [$other->id])->assertConflict()->assertJsonPath('message', InvitePartnersFromApp::EVENT_CLOSED);
});

it('replays the same response for a repeated idempotency key', function () {
    ['token' => $token, 'sr' => $sr] = appInviteSetup();
    $partner = sourcingPartner('catering');
    $key = (string) Str::uuid();

    appInvite($token, $sr->id, [$partner->id], $key)->assertOk()->assertJsonPath('data.sent', 1);
    appInvite($token, $sr->id, [$partner->id], $key)->assertOk()->assertJsonPath('data.sent', 1);

    expect(QuotationRequest::query()->count())->toBe(1);
});
