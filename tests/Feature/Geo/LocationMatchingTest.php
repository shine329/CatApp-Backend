<?php

declare(strict_types=1);

use App\Modules\Events\Models\Event;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Kochi (MG Road), Thrissur, Aluva: Aluva is ~21 km from Kochi, Thrissur ~67 km.
const GEO_KOCHI = ['lat' => 9.9312, 'lng' => 76.2673];
const GEO_THRISSUR = ['lat' => 10.5276, 'lng' => 76.2144];
const GEO_ALUVA = ['lat' => 10.1004, 'lng' => 76.3570];

// ------------------------------------------------------------------ partner input

it('accepts service areas with a picked place, old shapes and strings, and dedupes', function () {
    partnersSeedServices();
    $staff = partnersStaffWith(['partners.view', 'partners.manage']);

    $data = $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', partnersInput([
        'serviceAreas' => [
            ['city' => 'Kochi', 'radiusKm' => 20, 'placeId' => 'pl-kochi', ...GEO_KOCHI],
            ['city' => 'Ernakulam', 'radiusKm' => 25, 'placeId' => 'pl-kochi', ...GEO_KOCHI], // same place: later wins
            ['city' => 'Thrissur', 'radiusKm' => 40],
            'thrissur', // same city, no place id: later wins (default radius)
        ],
        'location' => ['lat' => 9.95, 'lng' => 76.28, 'placeId' => 'pl-base'],
    ]))->assertCreated()->json('data');

    expect($data['serviceAreas'])->toBe([
        ['city' => 'Ernakulam', 'radiusKm' => 25, 'placeId' => 'pl-kochi', 'lat' => 9.9312, 'lng' => 76.2673],
        ['city' => 'thrissur', 'radiusKm' => 25],
    ])->and($data['location'])->toBe(['lat' => 9.95, 'lng' => 76.28, 'placeId' => 'pl-base']);
});

it('rejects half or out-of-range coordinates on areas and location', function (array $body, string $field, string $message) {
    partnersSeedServices();
    $staff = partnersStaffWith(['partners.view', 'partners.manage']);

    $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', partnersInput($body))
        ->assertUnprocessable()
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'area lat only' => [['serviceAreas' => [['city' => 'Kochi', 'radiusKm' => 5, 'lat' => 9.9]]], 'serviceAreas', 'Send both latitude and longitude, or neither'],
    'area lat range' => [['serviceAreas' => [['city' => 'Kochi', 'radiusKm' => 5, 'lat' => 99, 'lng' => 76]]], 'serviceAreas', 'Latitude must be a number from -90 to 90'],
    'location lng range' => [['location' => ['lat' => 9.9, 'lng' => 200]], 'location', 'Longitude must be a number from -180 to 180'],
    'location not object' => [['location' => 'Kochi'], 'location', 'Send the location as { lat, lng, placeId? }'],
]);

it('sets, changes and clears the partner location on update, returned in detail and rows', function () {
    partnersSeedServices();
    $staff = partnersStaffWith(['partners.view', 'partners.manage']);
    $partner = partnersMake(['business_name' => 'Base Caterers']);

    $update = fn (array $body) => $this->actingAs($staff, 'staff')
        ->patchJson("/api/v1/admin/partners/{$partner->id}", $body, ['If-Unmodified-Since-Version' => (string) $partner->refresh()->version]);

    $update(['location' => GEO_KOCHI])->assertOk();
    $detail = $this->actingAs($staff, 'staff')->getJson("/api/v1/admin/partners/{$partner->id}")->assertOk()->json('data.partner');
    expect($detail['location'])->toBe(GEO_KOCHI);

    $row = $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/partners')->assertOk()->json('data.0');
    expect($row['location'])->toBe(GEO_KOCHI)->and($row['distanceKm'])->toBeNull();

    $update(['location' => null])->assertOk();
    expect($partner->refresh()->location_lat)->toBeNull()
        ->and($this->actingAs($staff, 'staff')->getJson("/api/v1/admin/partners/{$partner->id}")->json('data.partner'))->toHaveKey('location', null);
});

it('keeps the version when the same areas are saved again', function () {
    partnersSeedServices();
    $staff = partnersStaffWith(['partners.view', 'partners.manage']);
    $partner = partnersMake(['service_areas' => [['city' => 'Kochi', 'radiusKm' => 20, 'placeId' => 'p1', ...GEO_KOCHI]]]);
    $version = $partner->version;

    $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/partners/{$partner->id}", [
        'serviceAreas' => [['city' => 'Kochi', 'radiusKm' => 20, 'placeId' => 'p1', ...GEO_KOCHI]],
    ], ['If-Unmodified-Since-Version' => (string) $version])->assertOk();

    expect($partner->refresh()->version)->toBe($version);
});

it('takes picked areas and a base location on public partner applications', function () {
    partnersSeedServices();

    $res = $this->postJson('/api/v1/public/partner-applications', [
        'businessName' => 'Geo Caterers', 'contactName' => 'Anil', 'phone' => '9847012345', 'email' => 'geo@x.test',
        'password' => 'long-enough-1', 'city' => 'Kochi', 'serviceCategoryIds' => ['catering'],
        'serviceAreas' => ['Aluva', ['city' => 'Kochi', 'radiusKm' => 15, 'placeId' => 'pl-k', ...GEO_KOCHI]],
        'location' => GEO_KOCHI,
    ], ['Idempotency-Key' => 'geo-register-1']);
    $res->assertCreated();

    $p = ServicePartner::query()->where('email', 'geo@x.test')->sole();
    expect($p->service_areas)->toEqual([
        ['city' => 'Aluva', 'radiusKm' => 25],
        ['city' => 'Kochi', 'radiusKm' => 15, 'placeId' => 'pl-k', 'lat' => 9.9312, 'lng' => 76.2673],
    ])->and($p->locationApi())->toBe(GEO_KOCHI);
});

// ------------------------------------------------------------------ events

it('stores event coordinates on staff create and returns them', function () {
    eventsSeed();
    $event = eventsCreate(['locationLat' => GEO_KOCHI['lat'], 'locationLng' => GEO_KOCHI['lng'], 'locationPlaceId' => 'pl-kochi']);

    expect([$event->location_lat, $event->location_lng, $event->location_place_id])->toBe([9.9312, 76.2673, 'pl-kochi']);
    $data = $this->actingAs(staffUser(), 'staff')->getJson("/api/v1/admin/events/{$event->id}")->assertOk()->json('data.event');
    expect($data)->toMatchArray(['locationLat' => 9.9312, 'locationLng' => 76.2673, 'locationPlaceId' => 'pl-kochi']);
});

it('rejects half coordinates on staff create', function () {
    eventsSeed();
    $this->actingAs(staffUser(), 'staff')->postJson('/api/v1/admin/events', eventsStaffInput(['customerId' => customersMake()->id, 'locationLat' => 9.9]))
        ->assertUnprocessable()->assertJsonPath('errors.locationLat.0', 'Send both latitude and longitude, or neither');
});

it('treats a coordinate change as material on staff update, and clears the point with the text', function () {
    eventsSeed();
    $staff = staffUser();
    $event = eventsCreate(['locationLat' => GEO_KOCHI['lat'], 'locationLng' => GEO_KOCHI['lng']], $staff);
    $patch = fn (array $body) => $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/events/{$event->id}", $body, ['If-Unmodified-Since-Version' => (string) $event->refresh()->version]);

    $patch(['locationLat' => GEO_ALUVA['lat'], 'locationLng' => GEO_ALUVA['lng'], 'locationPlaceId' => 'pl-aluva'])->assertOk()
        ->assertJsonPath('data.locationPlaceId', 'pl-aluva');
    expect(DB::table('requirement_revisions')->whereIn('service_request_id', DB::table('service_requests')->where('event_id', $event->id)->pluck('id'))->count())->toBe(2);

    // New text without a point drops the old point.
    $patch(['location' => 'Aluva town'])->assertOk()->assertJsonPath('data.locationLat', null)->assertJsonPath('data.locationPlaceId', null);

    $patch(['location' => 'Kochi', ...array_combine(['locationLat', 'locationLng'], array_values(GEO_KOCHI))])->assertOk();
    $patch(['location' => ''])->assertOk()->assertJsonPath('data.locationLat', null);
});

it('saves coordinates on app drafts and returns them', function () {
    eventsSeed();
    $token = customerSignIn()['token'];
    $draft = eventsAppDraft($token, ['location' => 'Kochi', 'locationLat' => GEO_KOCHI['lat'], 'locationLng' => GEO_KOCHI['lng'], 'locationPlaceId' => 'pl-k']);

    expect($draft)->toMatchArray(['location' => 'Kochi', 'locationLat' => 9.9312, 'locationLng' => 76.2673, 'locationPlaceId' => 'pl-k']);

    $cleared = eventsApp($token, 'PATCH', "/events/{$draft['id']}", ['location' => ''], ['If-Unmodified-Since-Version' => (string) $draft['version']])
        ->assertOk()->json('data');
    expect($cleared)->toMatchArray(['locationLat' => null, 'locationLng' => null, 'locationPlaceId' => null]);
});

// ------------------------------------------------------------------ eligibility

it('matches by radius when the event has coordinates, falls back to names, and sorts by distance', function () {
    $event = sourcingVerifiedEvent(['catering'], ['location' => 'Ernakulam']);
    Event::query()->whereKey($event->id)->update(['location_lat' => GEO_KOCHI['lat'], 'location_lng' => GEO_KOCHI['lng']]);
    $sr = sourcingServiceRequest($event);

    // Aluva centre, 25 km: covers Kochi (~21 km). Distance to the area centre.
    $near = sourcingPartner('catering', 'Aluva', ['business_name' => 'Near', 'service_areas' => [['city' => 'Aluva', 'radiusKm' => 25, ...GEO_ALUVA]]]);
    // Thrissur centre, 30 km: does not reach Kochi (~67 km).
    sourcingPartner('catering', 'Thrissur', ['business_name' => 'Short Reach', 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 30, ...GEO_THRISSUR]]]);
    // Thrissur centre, 100 km, with a base point in Thrissur: distance to the base.
    $wide = sourcingPartner('catering', 'Thrissur', ['business_name' => 'Wide', 'location_lat' => GEO_THRISSUR['lat'], 'location_lng' => GEO_THRISSUR['lng'], 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 100, ...GEO_THRISSUR]]]);
    // No coordinates anywhere: the name fallback still matches the event text.
    $named = sourcingPartner('catering', 'Ernakulam', ['business_name' => 'By Name']);

    $rows = $this->actingAs($event->executive, 'staff')
        ->getJson("/api/v1/admin/service-requests/{$sr->id}/eligible-partners")->assertOk()->json('data');

    expect(array_map(fn ($r) => [$r['businessName'], $r['eligible'], $r['distanceKm']], $rows))->toBe([
        ['Near', true, 21.2],
        ['Wide', true, 66.6],
        ['By Name', true, null],
        ['Short Reach', false, null],
    ]);
    expect($rows[3]['reasons'])->toBe(['Does not cover Ernakulam']);
    expect([$near->id, $wide->id, $named->id])->toBe(array_slice(array_column($rows, 'partnerId'), 0, 3));
});

it('keeps name matching when the event has no coordinates', function () {
    $event = sourcingVerifiedEvent(['catering'], ['location' => 'Kochi']);
    $sr = sourcingServiceRequest($event);
    sourcingPartner('catering', 'Thrissur', ['business_name' => 'Area Kochi', 'service_areas' => [['city' => 'kochi', 'radiusKm' => 5, ...GEO_THRISSUR]]]);

    $rows = $this->actingAs($event->executive, 'staff')
        ->getJson("/api/v1/admin/service-requests/{$sr->id}/eligible-partners")->assertOk()->json('data');

    // An area with coordinates is matched by radius only when the event has a point; without one its name still counts.
    expect($rows[0])->toMatchArray(['businessName' => 'Area Kochi', 'eligible' => true, 'distanceKm' => null]);
});

// ------------------------------------------------------------------ lists

it('filters the admin partner list near a point, with distances, nearest first', function () {
    partnersSeedServices();
    $staff = partnersStaffWith(['partners.view']);
    partnersMake(['business_name' => 'A Far', 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 100, ...GEO_THRISSUR]]]);
    partnersMake(['business_name' => 'B Near', 'service_areas' => [['city' => 'Aluva', 'radiusKm' => 25, ...GEO_ALUVA]]]);
    partnersMake(['business_name' => 'C Out', 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 10, ...GEO_THRISSUR]]]);
    partnersMake(['business_name' => 'D Text', 'city' => 'Ernakulam', 'service_areas' => []]);

    $res = $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/partners?nearLat=9.9312&nearLng=76.2673&per_page=1&page=2')->assertOk();
    expect($res->json('meta'))->toMatchArray(['total' => 2, 'currentPage' => 2, 'lastPage' => 2])
        ->and($res->json('data.0'))->toMatchArray(['businessName' => 'A Far', 'distanceKm' => 66.6]);

    $all = $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/partners?nearLat=9.9312&nearLng=76.2673&city=Ernakulam')->assertOk()->json('data');
    expect(array_map(fn ($r) => [$r['businessName'], $r['distanceKm']], $all))->toBe([['B Near', 21.2], ['A Far', 66.6], ['D Text', null]]);

    $this->actingAs($staff, 'staff')->getJson('/api/v1/admin/partners?nearLat=9.9')
        ->assertUnprocessable()->assertJsonPath('errors.nearLat.0', 'Send both latitude and longitude, or neither');
});

it('sorts app partners by distance near a point without dropping any, and filters by service', function () {
    partnersSeedServices();
    partnersMake(['business_name' => 'A No Coords', 'service_areas' => [['city' => 'Kochi', 'radiusKm' => 20]]]);
    partnersMake(['business_name' => 'B Far Food', 'phone' => '+919999999999', 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 10, ...GEO_THRISSUR]]]);
    partnersMake(['business_name' => 'C Near Food', 'service_areas' => [['city' => 'Aluva', 'radiusKm' => 25, ...GEO_ALUVA]]]);
    partnersMake(['business_name' => 'D Based Food', 'location_lat' => GEO_KOCHI['lat'], 'location_lng' => GEO_KOCHI['lng'], 'service_areas' => [['city' => 'Thrissur', 'radiusKm' => 5, ...GEO_THRISSUR]]]);
    partnersMake(['business_name' => 'E Lens', 'service_areas' => [['city' => 'Aluva', 'radiusKm' => 25, ...GEO_ALUVA]]], ['photography']);
    $token = customerSignIn()['token'];

    $list = $this->withToken($token)->getJson('/api/v1/app/partners?lat=9.9312&lng=76.2673&serviceCategoryId=catering')->assertOk()->json('data');
    // Base location first (0 km, but its only area does not reach); then covering; then a non-covering area centre; unknown last.
    expect(array_map(fn ($r) => [$r['businessName'], $r['distanceKm'], $r['servesHere']], $list))->toBe([
        ['D Based Food', 0, false], // JSON has no 0.0: clients read a number
        ['C Near Food', 21.2, true],
        ['B Far Food', 66.6, false],
        ['A No Coords', null, false],
    ])->and($list[2])->not->toHaveKeys(['phone', 'email', 'address', 'location']);

    $plain = $this->withToken($token)->getJson('/api/v1/app/partners')->assertOk()->json('data');
    expect($plain)->toHaveCount(5)->and($plain[0])->not->toHaveKeys(['distanceKm', 'servesHere']);
});

// ------------------------------------------------------------------ config & geocoding

it('serves the public Maps browser key, or null', function () {
    config(['services.google_maps.browser_key' => null]);
    $this->getJson('/api/v1/public/config')->assertOk()->assertExactJson(['data' => ['googleMapsBrowserKey' => null]]);

    config(['services.google_maps.browser_key' => 'browser-key-123']);
    $this->getJson('/api/v1/public/config')->assertOk()->assertJsonPath('data.googleMapsBrowserKey', 'browser-key-123');
});

it('explains how to set the server key and exits 0 without one', function () {
    config(['services.google_maps.server_key' => null]);
    $this->artisan('catapp:geocode-areas')->expectsOutputToContain('GOOGLE_MAPS_SERVER_KEY is not set')->assertExitCode(0);
});

it('geocodes missing areas and base locations: dry run, then --apply, listing failures', function () {
    partnersSeedServices();
    config(['services.google_maps.server_key' => 'server-secret-key']);
    $partner = partnersMake(['business_name' => 'Geo', 'city' => 'Kochi', 'address' => '', 'service_areas' => [
        ['city' => 'Aluva', 'radiusKm' => 20],
        ['city' => 'Nowhere', 'radiusKm' => 20],
        ['city' => 'Thrissur', 'radiusKm' => 30, 'placeId' => 'keep', ...GEO_THRISSUR],
    ]]);
    Http::fake(function ($request) {
        $address = $request['address'];
        $hits = ['Aluva' => [GEO_ALUVA, 'pl-aluva'], 'Kochi' => [GEO_KOCHI, 'pl-kochi']];
        if (! isset($hits[$address])) {
            return Http::response(['status' => 'ZERO_RESULTS', 'results' => []]);
        }
        [$p, $id] = $hits[$address];

        return Http::response(['status' => 'OK', 'results' => [['place_id' => $id, 'geometry' => ['location' => $p]]]]);
    });

    $this->artisan('catapp:geocode-areas')
        ->expectsOutputToContain('Dry run')
        ->doesntExpectOutputToContain('server-secret-key')
        ->assertExitCode(0);
    expect($partner->refresh()->service_areas[0])->not->toHaveKey('lat');

    $this->artisan('catapp:geocode-areas --apply')->expectsOutputToContain('Updated 1 partner(s).')->assertExitCode(0);
    $partner->refresh();
    expect($partner->service_areas[0])->toMatchArray(['city' => 'Aluva', 'placeId' => 'pl-aluva', 'lat' => 10.1004, 'lng' => 76.357])
        ->and($partner->service_areas[1])->not->toHaveKey('lat')
        ->and($partner->service_areas[2]['placeId'])->toBe('keep')
        ->and($partner->locationApi())->toBe([...GEO_KOCHI, 'placeId' => 'pl-kochi']);

    Http::assertSent(fn ($request) => $request['region'] === 'in');
});
