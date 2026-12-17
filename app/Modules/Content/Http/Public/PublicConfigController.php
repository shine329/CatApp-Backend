<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Public;

use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * `GET /public/config`: settings the clients need before sign-in. The Google
 * Maps browser key is public by design (restricted by HTTP referrer in Google
 * Cloud); null when not configured.
 */
final class PublicConfigController
{
    public function show(): JsonResponse
    {
        $key = config('services.google_maps.browser_key');

        return ApiResponse::data([
            'googleMapsBrowserKey' => is_string($key) && trim($key) !== '' ? trim($key) : null,
        ]);
    }
}
