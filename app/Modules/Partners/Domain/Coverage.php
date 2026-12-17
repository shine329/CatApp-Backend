<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Geo\GeoPoint;

/**
 * Does a partner serve a place? (location-based matching)
 *
 * - When the place has coordinates, a service area with coordinates covers
 *   it if the haversine distance from the area centre is within `radiusKm`.
 * - Areas without coordinates, and the partner's home city, fall back to a
 *   case-insensitive match of the place's text against the city name.
 * - Without coordinates only the text match applies (the M1 behaviour).
 *
 * `distanceKm` (1 decimal) is from the place to the partner's base
 * `location` when set, else to the nearest covering area centre; null when
 * neither is known or the place has no coordinates. `nearestKm` is the same
 * but to the nearest area centre with coordinates, covering or not (for lists
 * that sort by distance instead of filtering).
 */
final class Coverage
{
    /** @return array{covers: bool, distanceKm: float|null, nearestKm: float|null} */
    public static function of(ServicePartner $p, string $placeText, ?GeoPoint $point): array
    {
        $needle = mb_strtolower(trim($placeText));
        $covers = $needle !== '' && mb_strtolower(trim($p->city)) === $needle;
        $nearestArea = null;
        $nearestAny = null;

        foreach ($p->service_areas as $area) {
            $centre = GeoPoint::of($area['lat'] ?? null, $area['lng'] ?? null);
            if ($centre !== null && $point !== null) {
                $d = $point->distanceKm($centre);
                $nearestAny = $nearestAny === null ? $d : min($nearestAny, $d);
                if ($d <= $area['radiusKm']) {
                    $covers = true;
                    $nearestArea = $nearestArea === null ? $d : min($nearestArea, $d);
                }

                continue;
            }
            if ($needle !== '' && mb_strtolower(trim($area['city'])) === $needle) {
                $covers = true;
            }
        }

        $distance = null;
        $nearest = null;
        if ($point !== null) {
            $base = $p->locationPoint();
            $toBase = $base !== null ? $point->distanceKm($base) : null;
            $distance = $toBase ?? $nearestArea;
            $nearest = $toBase ?? $nearestAny;
        }
        $round = fn (?float $km): ?float => $km === null ? null : GeoPoint::roundKm($km);

        return ['covers' => $covers, 'distanceKm' => $round($distance), 'nearestKm' => $round($nearest)];
    }

    /**
     * Sorts rows by `distanceKm` ascending, nulls last; stable otherwise.
     *
     * @template T of array{distanceKm: float|null}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    public static function sortByDistance(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $i => $row) {
            $indexed[] = [$i, $row];
        }
        usort($indexed, function (array $a, array $b): int {
            $da = $a[1]['distanceKm'];
            $db = $b[1]['distanceKm'];
            if ($da === null || $db === null) {
                return [$da === null, $a[0]] <=> [$db === null, $b[0]];
            }

            return [$da, $a[0]] <=> [$db, $b[0]];
        });

        return array_map(fn (array $x) => $x[1], $indexed);
    }
}
