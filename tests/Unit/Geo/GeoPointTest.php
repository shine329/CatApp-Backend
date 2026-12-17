<?php

declare(strict_types=1);

use App\Modules\Partners\Domain\Coverage;
use App\Shared\Geo\GeoPoint;

it('measures haversine distances in km', function () {
    $kochi = new GeoPoint(9.9312, 76.2673);
    $thrissur = new GeoPoint(10.5276, 76.2144);

    expect(GeoPoint::roundKm($kochi->distanceKm($thrissur)))->toBe(66.6)
        ->and($kochi->distanceKm($kochi))->toBe(0.0);
});

it('parses lat/lng pairs: both or neither, numbers in range', function () {
    expect(GeoPoint::parse(null, null))->toBe([null, null])
        ->and(GeoPoint::parse('', ''))->toBe([null, null])
        ->and(GeoPoint::parse(9.9, null)[1])->toBe('Send both latitude and longitude, or neither')
        ->and(GeoPoint::parse(91, 10)[1])->toBe('Latitude must be a number from -90 to 90')
        ->and(GeoPoint::parse(10, -181)[1])->toBe('Longitude must be a number from -180 to 180')
        ->and(GeoPoint::parse('abc', 10)[1])->toBe('Latitude must be a number from -90 to 90');

    [$p] = GeoPoint::parse('9.93', 76);
    expect($p?->lat)->toBe(9.93)->and($p?->lng)->toBe(76.0);
});

it('sorts rows by distance with nulls last, keeping order on ties', function () {
    $rows = [
        ['id' => 'a', 'distanceKm' => null],
        ['id' => 'b', 'distanceKm' => 5.0],
        ['id' => 'c', 'distanceKm' => 1.2],
        ['id' => 'd', 'distanceKm' => null],
        ['id' => 'e', 'distanceKm' => 5.0],
    ];

    expect(array_column(Coverage::sortByDistance($rows), 'id'))->toBe(['c', 'b', 'e', 'a', 'd']);
});
