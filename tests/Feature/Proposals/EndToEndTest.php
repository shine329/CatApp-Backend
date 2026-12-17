<?php

declare(strict_types=1);

use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Quotations\Database\Seeders\CommissionRuleSeeder;
use Illuminate\Support\Carbon;

/*
 * The M2 outcome (design § 13, spec § 10 "End-to-end"), driven through HTTP
 * across the Events, Sourcing, Quotations and Proposals packages:
 *
 *   customer submits in the app (M1) → staff verify and assign →
 *   eligibility → quotation requests → the partner drafts and submits →
 *   staff approve the quotation (pricing) → create a proposal → submit
 *   (auto-approved) → publish → the app lists it → the customer accepts →
 *   the console workspace shows the decision and `bookingConfirmationPending`;
 *   the app shows `booking_confirmation_pending`.
 */
beforeEach(function (): void {
    eventsSeed();
    // WP-B's deploy-safe commission rules (catering 10 %), so the price carries a commission.
    $this->seed(CommissionRuleSeeder::class);
});

it('runs enquiry to customer acceptance end to end', function () {
    // 1. The customer submits an event request in the app.
    $token = customerSignIn('9876500042')['token'];
    $draft = eventsAppDraft($token, ['location' => 'Kochi']);
    $eventId = $draft['id'];
    eventsAppSubmit($token, $eventId)->assertOk();

    // 2. Operations verifies the requirements and assigns an executive.
    $ops = proposalsTOps();
    $exec = sourcingExecutive('Asha Executive');
    proposalsTAdmin($ops, 'POST', "/events/{$eventId}/verify-requirements")->assertNoContent();
    proposalsTAdmin($ops, 'POST', '/events/assign', ['eventIds' => [$eventId], 'executiveId' => $exec->id])->assertNoContent();
    $workspace = proposalsTAdmin($exec, 'GET', "/events/{$eventId}")->assertOk()->json('data');
    $srId = $workspace['serviceRequests'][0]['id'];

    // 3. Eligibility: a verified Kochi caterer is eligible.
    $partner = sourcingPartner('catering', 'Kochi');
    $candidates = proposalsTAdmin($exec, 'GET', "/service-requests/{$srId}/eligible-partners")->assertOk()->json('data');
    $candidate = collect($candidates)->firstWhere('partnerId', $partner->id);
    expect($candidate)->not->toBeNull()->and($candidate['eligible'])->toBeTrue();

    // 4. Quotation requests go out.
    proposalsTAdmin($exec, 'POST', "/service-requests/{$srId}/invitations", [
        'partnerIds' => [$partner->id],
        'deadline' => Carbon::now()->addHours(48)->toIso8601ZuluString(),
    ], proposalsTKey())->assertOk()->assertJsonPath('data.sent', 1)->assertJsonPath('data.skipped', []);
    proposalsTAdmin($exec, 'GET', "/events/{$eventId}")->assertOk()->assertJsonPath('data.status', 'collectingQuotations');
    eventsApp($token, 'GET', "/events/{$eventId}")->assertOk()->assertJsonPath('data.status', 'collecting_quotations');

    // 5. The partner drafts and submits a quotation.
    forgetGuards();
    partnersSignIn(sourcingPartnerUser($partner));
    $request = test()->getJson('/api/v1/partner/requests')->assertOk()->json('data.0');
    $invitationId = $request['invitation']['id'];
    $quotation = test()->postJson("/api/v1/partner/requests/{$invitationId}/quotations", quotationsContent())
        ->assertCreated()->json('data.quotation');
    test()->postJson("/api/v1/partner/quotations/{$quotation['id']}/submit", [], proposalsTKey())->assertOk();
    test()->postJson('/api/v1/auth/logout')->assertSuccessful();

    // 6. Staff approve the quotation; the pricing decision is created.
    proposalsTAdmin($ops, 'POST', "/quotations/{$quotation['id']}/approve", ['version' => 1])->assertNoContent();
    $options = proposalsTAdmin($exec, 'GET', "/events/{$eventId}/proposal-options")->assertOk()->json('data');
    expect($options[0]['quotations'])->toHaveCount(1)->and($options[0]['quotations'][0]['customerPrice'])->toBeGreaterThan(9_450_000);

    // 7. The executive creates, submits (auto-approved) and publishes a proposal.
    $proposal = proposalsTCreate($exec, $eventId);
    expect($proposal['draft']['packages'][0]['lines'][0]['quotationId'])->toBe($quotation['id']);
    proposalsTAdmin($exec, 'POST', "/proposals/{$proposal['id']}/submit-for-approval")->assertNoContent();
    proposalsTAdmin($exec, 'POST', "/proposals/{$proposal['id']}/publish", [], proposalsTKey())->assertOk()->assertJsonPath('data.status', 'published');
    eventsApp($token, 'GET', "/events/{$eventId}")->assertOk()->assertJsonPath('data.status', 'quotations_available');

    // 8. The app lists the proposal and the customer accepts it.
    $offers = eventsApp($token, 'GET', "/events/{$eventId}/proposals")->assertOk()->json('data');
    expect($offers)->toHaveCount(1)->and($offers[0]['status'])->toBe('published')->and($offers[0]['canRespond'])->toBeTrue();
    eventsApp($token, 'GET', "/proposals/{$proposal['id']}")->assertOk();
    $accepted = eventsApp($token, 'POST', "/proposals/{$proposal['id']}/decision", [
        'kind' => 'accept',
        'packageId' => $offers[0]['packages'][0]['id'],
    ], proposalsTKey())->assertOk()->json('data');
    expect($accepted['proposal']['status'])->toBe('accepted')->and($accepted['decision']['kind'])->toBe('accept');
    expect(AcceptedLine::query()->where('event_id', $eventId)->count())->toBe(1);

    // 9. The console workspace shows the decision and the new status.
    $workspace = proposalsTAdmin($exec, 'GET', "/events/{$eventId}")->assertOk()->json('data');
    expect($workspace['status'])->toBe('bookingConfirmationPending')
        ->and(collect($workspace['decisions'])->pluck('kind')->all())->toContain('accepted')
        ->and(collect($workspace['proposals'])->firstWhere('id', $proposal['id'])['status'])->toBe('accepted');

    // 10. The app shows booking confirmation pending.
    eventsApp($token, 'GET', "/events/{$eventId}")->assertOk()->assertJsonPath('data.status', 'booking_confirmation_pending');
    $services = eventsApp($token, 'GET', "/events/{$eventId}/service-requests")->assertOk()->json('data');
    expect($services[0]['status'])->toBe('accepted_pending_confirmation')
        ->and($services[0]['acceptedProposalId'] ?? null)->toBe($proposal['id']);
});
