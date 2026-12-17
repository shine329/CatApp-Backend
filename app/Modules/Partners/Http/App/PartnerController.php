<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\App;

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\Coverage;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Geo\GeoQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Partner profiles in the customer app (`/app/partners`, spec § 5.7): verified and active only. */
final class PartnerController
{
    /**
     * `GET /app/partners` — not paginated, by business name. Optional
     * `serviceCategoryId` (filters). With `lat` + `lng` every partner is still
     * listed, nearest first (unknown last), each with `distanceKm` (to the base
     * location, else the nearest area centre with coordinates, covering or
     * not) and `servesHere` (an area covers the point). Event matching and the
     * admin `nearLat` filter stay strict.
     */
    public function index(Request $request): JsonResponse
    {
        $point = GeoQuery::point($request, 'lat', 'lng');
        $query = self::visible()->with(PartnerProfileResource::RELATIONS);

        $service = $request->query('serviceCategoryId');
        if (is_string($service) && $service !== '') {
            $query->whereHas('services', fn (Builder $s) => $s->where('service_category_id', $service));
        }

        $partners = $query->orderBy('business_name')->orderBy('id')->get();

        $rows = [];
        foreach ($partners as $p) {
            $coverage = $point !== null ? Coverage::of($p, '', $point) : null;
            $rows[] = ['partner' => $p, 'distanceKm' => $coverage['nearestKm'] ?? null, 'servesHere' => $coverage['covers'] ?? false];
        }
        if ($point !== null) {
            $rows = Coverage::sortByDistance($rows);
        }

        // `distanceKm` and `servesHere` only when a point was given: the plain list keeps its M1 shape.
        return ApiResponse::data(array_map(fn (array $r): array => [
            ...(new PartnerProfileResource($r['partner']))->toArray($request),
            ...($point !== null ? ['distanceKm' => $r['distanceKm'], 'servesHere' => $r['servesHere']] : []),
        ], $rows));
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
