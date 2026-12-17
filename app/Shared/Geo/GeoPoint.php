<?php

declare(strict_types=1);

namespace App\Shared\Geo;

/**
 * A WGS84 point (degrees). Distances use the haversine formula on a sphere
 * of radius 6371 km: good to well under 1% at the distances service areas
 * cover, and needs no PostGIS.
 */
final readonly class GeoPoint
{
    public const EARTH_RADIUS_KM = 6371.0;

    public function __construct(public float $lat, public float $lng) {}

    /**
     * Reads a lat/lng pair from request values. Returns `[point, null]`,
     * `[null, null]` when both are absent, or `[null, message]` when only one
     * is given or either is not a number in range.
     *
     * @return array{0: self|null, 1: string|null}
     */
    public static function parse(mixed $lat, mixed $lng): array
    {
        $absent = fn (mixed $v): bool => $v === null || $v === '';
        if ($absent($lat) && $absent($lng)) {
            return [null, null];
        }
        if ($absent($lat) || $absent($lng)) {
            return [null, 'Send both latitude and longitude, or neither'];
        }
        $la = self::number($lat);
        $ln = self::number($lng);
        if ($la === null || $la < -90 || $la > 90) {
            return [null, 'Latitude must be a number from -90 to 90'];
        }
        if ($ln === null || $ln < -180 || $ln > 180) {
            return [null, 'Longitude must be a number from -180 to 180'];
        }

        return [new self($la, $ln), null];
    }

    /** From stored columns (either null → null). */
    public static function of(float|int|string|null $lat, float|int|string|null $lng): ?self
    {
        return $lat === null || $lng === null ? null : new self((float) $lat, (float) $lng);
    }

    public function distanceKm(self $other): float
    {
        $dLat = deg2rad($other->lat - $this->lat);
        $dLng = deg2rad($other->lng - $this->lng);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->lat)) * cos(deg2rad($other->lat)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }

    /** Distance rounded for display: 1 decimal. */
    public static function roundKm(float $km): float
    {
        return round($km, 1);
    }

    private static function number(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v) ? (float) $v : null;
        }
        if (is_string($v) && is_numeric(trim($v))) {
            $f = (float) trim($v);

            return is_finite($f) ? $f : null;
        }

        return null;
    }
}
