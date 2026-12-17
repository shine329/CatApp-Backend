<?php

declare(strict_types=1);

namespace App\Shared\Geo;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Reads an optional lat/lng pair from query parameters; 422 when half-given or out of range. */
final class GeoQuery
{
    public static function point(Request $request, string $latKey, string $lngKey): ?GeoPoint
    {
        [$point, $error] = GeoPoint::parse($request->query($latKey), $request->query($lngKey));
        if ($error !== null) {
            throw ValidationException::withMessages([$latKey => [$error]]);
        }

        return $point;
    }
}
