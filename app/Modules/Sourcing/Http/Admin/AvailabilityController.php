<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Http\Admin;

use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Support\AvailabilityRange;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `GET /admin/partners/{id}/availability?from&to` (mock `partnerAvailability`, M2 spec § 4.2). */
final class AvailabilityController
{
    public function show(Request $request, string $id): JsonResponse
    {
        abort_if(! ServicePartner::query()->whereKey($id)->exists(), 404, 'Partner not found.');
        [$from, $to] = AvailabilityRange::from($request);

        return ApiResponse::data(AvailabilityRange::marks($id, $from, $to));
    }
}
