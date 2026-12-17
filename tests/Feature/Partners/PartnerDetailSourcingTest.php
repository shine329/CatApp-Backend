<?php

declare(strict_types=1);

it('shows the partner invitations, submitted quotations and stats on the console detail', function () {
    $s = sourcingScenario(['catering'], publish: false);
    $partner = $s['partners']['catering'];
    $invitation = $s['invitations']['catering'];
    $quotation = $s['quotations']['catering'];

    // A second invitation whose quotation is still a draft: listed as an invitation, its draft hidden.
    $other = sourcingVerifiedEvent(['catering'], ['name' => 'Second event']);
    $draftInvite = sourcingInvitation(sourcingServiceRequest($other, 'catering'), $partner);

    $this->actingAs(staffUser(), 'staff');
    $data = $this->getJson("/api/v1/admin/partners/{$partner->id}")->assertOk()->json('data');

    expect(array_column($data['invitations'], 'id'))->toEqualCanonicalizing([$invitation->id, $draftInvite->id])
        ->and(collect($data['invitations'])->firstWhere('id', $draftInvite->id)['eventName'])->toBe('Second event')
        ->and(array_column($data['quotations'], 'id'))->toBe([$quotation->id])
        ->and($data['stats']['requests'])->toBe(2)
        ->and($data['stats']['quotes'])->toBe(1)
        ->and($data['stats']['bookings'])->toBe(0);
});

it('keeps the detail empty for a partner with no invitations', function () {
    $partner = sourcingPartner();

    $this->actingAs(staffUser(), 'staff');
    $data = $this->getJson("/api/v1/admin/partners/{$partner->id}")->assertOk()->json('data');

    expect($data['invitations'])->toBe([])
        ->and($data['quotations'])->toBe([])
        ->and($data['stats']['requests'])->toBe(0);
});
