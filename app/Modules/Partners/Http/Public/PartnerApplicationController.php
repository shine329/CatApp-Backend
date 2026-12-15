<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Public;

use App\Modules\Partners\Actions\RegisterPartnerApplication;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PartnerApplicationController
{
    /** `POST /public/partner-applications` → 201 `{ reference }` (spec § 5.4). */
    public function store(Request $request, RegisterPartnerApplication $register): JsonResponse
    {
        $partner = $register($request->all());

        return ApiResponse::created(['reference' => $partner->reference]);
    }
}
