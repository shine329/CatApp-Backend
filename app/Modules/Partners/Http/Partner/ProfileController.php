<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Partner;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Actions\AddPartnerDocument;
use App\Modules\Partners\Actions\AddPortfolioItem;
use App\Modules\Partners\Actions\RemovePortfolioItem;
use App\Modules\Partners\Actions\UpdateOwnProfile;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in partner's own profile (`/partner`, spec § 5.5). Always scoped to that partner. */
final class ProfileController
{
    /** `GET /partner/profile` */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::data(new OwnProfileResource(self::partner($request)));
    }

    /** `PATCH /partner/profile` — optional If-Unmodified-Since-Version. */
    public function update(Request $request, UpdateOwnProfile $update): JsonResponse
    {
        $partner = self::partner($request);
        VersionCheck::assert($request, $partner);

        return ApiResponse::data(new OwnProfileResource($update(self::actor($request), $partner, $request->all())));
    }

    /** `POST /partner/portfolio` → 204. */
    public function addPortfolio(Request $request, AddPortfolioItem $add): JsonResponse
    {
        $add(self::actor($request), self::partner($request), $request->all());

        return ApiResponse::noContent();
    }

    /** `DELETE /partner/portfolio/{id}` → 204. */
    public function removePortfolio(Request $request, string $id, RemovePortfolioItem $remove): JsonResponse
    {
        $remove(self::partner($request), $id);

        return ApiResponse::noContent();
    }

    /** `POST /partner/documents` `{ type, label?, attachmentId }` → 201 own profile (decision 10). */
    public function addDocument(Request $request, AddPartnerDocument $add): JsonResponse
    {
        $partner = $add(self::actor($request), self::partner($request), $request->all());

        return ApiResponse::created(new OwnProfileResource($partner));
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }

    private static function partner(Request $request): ServicePartner
    {
        $user = self::actor($request);
        $partner = $user->partner_id !== null ? ServicePartner::query()->find($user->partner_id) : null;
        abort_if($partner === null, 403, 'Partner workspace only.');

        return $partner;
    }
}
