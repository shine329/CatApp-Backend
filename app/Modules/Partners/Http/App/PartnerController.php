<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\App;

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Partner profiles in the customer app (`/app/partners`, spec § 5.7): verified and active only. */
final class PartnerController
{
    /** `GET /app/partners` — not paginated, by business name. */
    public function index(Request $request): JsonResponse
    {
        $partners = self::visible()
            ->with(PartnerProfileResource::RELATIONS)
            ->orderBy('business_name')
            ->orderBy('id')
            ->get();

        return ApiResponse::data($partners->map(fn (ServicePartner $p): array => (new PartnerProfileResource($p))->toArray($request))->values()->all());
    }

    /** `GET /app/partners/{id}` — 404 unless verified and active. */
    public function show(string $id): JsonResponse
    {
        $partner = strlen($id) === 26 ? self::visible()->find($id) : null;
        abort_if($partner === null, 404, 'Partner not found.');

        return ApiResponse::data(new PartnerProfileResource($partner));
    }

    /** @return Builder<ServicePartner> */
    private static function visible(): Builder
    {
        return ServicePartner::query()
            ->where('verification_status', VerificationStatus::Verified->value)
            ->where('account_status', AccountStatus::Active->value);
    }
}
