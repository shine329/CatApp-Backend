<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Events\Models\Event;
use App\Shared\Geo\GeoPoint;

/**
 * The picked point behind an event's `location` text: `locationLat`,
 * `locationLng` (both or neither) and `locationPlaceId` (only with a point).
 *
 * - Clearing the `location` text clears the point.
 * - Changing the text without sending the point also clears it: the old
 *   point described the old text.
 */
final class EventCoordinates
{
    public const KEYS = ['locationLat', 'locationLng', 'locationPlaceId'];

    /**
     * Reads the keys from a request body. Returns `[values, errors]`; values
     * is null when none of the keys (and no empty `location`) was sent.
     *
     * @param  array<array-key, mixed>  $b
     * @return array{0: array{locationLat: float|null, locationLng: float|null, locationPlaceId: string|null}|null, 1: array<string, list<string>>}
     */
    public static function parse(array $b): array
    {
        $cleared = ['locationLat' => null, 'locationLng' => null, 'locationPlaceId' => null];
        $textCleared = array_key_exists('location', $b) && (! is_string($b['location']) || trim($b['location']) === '');
        $sent = array_intersect_key($b, array_flip(self::KEYS)) !== [];
        if (! $sent) {
            return [$textCleared ? $cleared : null, []];
        }

        [$point, $error] = GeoPoint::parse($b['locationLat'] ?? null, $b['locationLng'] ?? null);
        if ($error !== null) {
            return [null, ['locationLat' => [$error]]];
        }
        $placeId = $b['locationPlaceId'] ?? null;
        if ($placeId !== null && (! is_string($placeId) || mb_strlen(trim($placeId)) > 255)) {
            return [null, ['locationPlaceId' => ['Place ids must be text under 255 characters']]];
        }
        if ($point === null || $textCleared) {
            return [$cleared, []];
        }

        return [[
            'locationLat' => $point->lat,
            'locationLng' => $point->lng,
            'locationPlaceId' => is_string($placeId) && trim($placeId) !== '' ? trim($placeId) : null,
        ], []];
    }

    /**
     * Writes parsed values (or the clear implied by a text change) to the
     * event. Call before changing `location`, so the old text is still there.
     *
     * @param  array<string, mixed>  $in  parsed input: `location` and the KEYS, when sent
     */
    public static function apply(Event $e, array $in): void
    {
        $sent = array_key_exists('locationLat', $in);
        $textChanged = array_key_exists('location', $in) && trim((string) $in['location']) !== trim($e->location);
        if (! $sent && ! $textChanged) {
            return;
        }
        $e->location_lat = $sent && is_float($in['locationLat']) ? $in['locationLat'] : null;
        $e->location_lng = $sent && is_float($in['locationLng'] ?? null) ? $in['locationLng'] : null;
        $e->location_place_id = $sent && is_string($in['locationPlaceId'] ?? null) ? $in['locationPlaceId'] : null;
    }

    public static function point(Event $e): ?GeoPoint
    {
        return GeoPoint::of($e->location_lat, $e->location_lng);
    }

    /**
     * Response fields (always present, null when unknown).
     *
     * @return array{locationLat: float|null, locationLng: float|null, locationPlaceId: string|null}
     */
    public static function present(Event $e): array
    {
        return ['locationLat' => $e->location_lat, 'locationLng' => $e->location_lng, 'locationPlaceId' => $e->location_place_id];
    }
}
