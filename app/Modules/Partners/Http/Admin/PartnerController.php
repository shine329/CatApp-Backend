<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Identity\Http\Console\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Actions\AddPartnerDocument;
use App\Modules\Partners\Actions\AddPartnerNote;
use App\Modules\Partners\Actions\ApplyVerificationAction;
use App\Modules\Partners\Actions\CreatePartner;
use App\Modules\Partners\Actions\ReviewPartnerDocument;
use App\Modules\Partners\Actions\SetPartnerLogin;
use App\Modules\Partners\Actions\UpdatePartner;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Queries\PartnerList;
use App\Modules\Sourcing\Support\PartnerStats;
use App\Shared\Geo\GeoQuery;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff partner screens (`/admin/partners`, spec § 5.3). */
final class PartnerController
{
    /** `GET /admin/partners` — paginated `PartnerRow` (partners.view). */
    public function index(Request $request): JsonResponse
    {
        $page = PartnerList::page(ListQuery::from($request), GeoQuery::point($request, 'nearLat', 'nearLng'));
        $ids = [];
        foreach ($page->items() as $row) {
            assert(is_array($row) && $row['partner'] instanceof ServicePartner);
            $ids[] = $row['partner']->id;
        }
        $stats = PartnerStats::forMany($ids);

        return ApiResponse::paginated($page, function (mixed $row) use ($request, $stats): array {
            assert(is_array($row) && $row['partner'] instanceof ServicePartner);
            $resource = new PartnerRowResource($row['partner']);
            $resource->distanceKm = is_float($row['distanceKm'] ?? null) ? $row['distanceKm'] : null;
            $resource->activeBookings = $stats[$row['partner']->id]['active'] ?? 0;

            return $resource->toArray($request);
        });
    }

    /** `GET /admin/partners/{id}` — `PartnerDetail` (partners.view). */
    public function show(string $id): JsonResponse
    {
        return ApiResponse::data(new PartnerDetailResource(self::find($id)));
    }

    /**
     * `POST /admin/partners` (partners.manage) → 201 `ServicePartner`. With
     * `inviteUser` the response also carries `invitedUser` (and
     * `devInviteToken` in `local`).
     */
    public function store(Request $request, CreatePartner $create): JsonResponse
    {
        $result = $create(self::actor($request), $request->all());

        $data = (new ServicePartnerResource($result['partner'], 'admin'))->toArray($request);
        if ($result['invitedUser'] !== null) {
            $data['invitedUser'] = (new UserResource($result['invitedUser']->refresh()))->toArray($request);
            if (app()->environment('local')) {
                $data['devInviteToken'] = $result['inviteToken'];
            }
        }

        return ApiResponse::created($data);
    }

    /** `PATCH /admin/partners/{id}` (partners.manage) — optional If-Unmodified-Since-Version. */
    public function update(Request $request, string $id, UpdatePartner $update): JsonResponse
    {
        $partner = self::find($id);
        VersionCheck::assert($request, $partner);

        return ApiResponse::data(new ServicePartnerResource($update(self::actor($request), $partner, $request->all()), 'admin'));
    }

    /** `POST /admin/partners/{id}/verification` `{ action, note? }` (partners.verify). */
    public function verification(Request $request, string $id, ApplyVerificationAction $apply): JsonResponse
    {
        $partner = $apply(self::actor($request), self::find($id), $request->input('action'), $request->input('note'));

        return ApiResponse::data(new ServicePartnerResource($partner, 'admin'));
    }

    /** `POST /admin/partners/{id}/documents/{documentId}/review` (partners.verify). */
    public function reviewDocument(Request $request, string $id, string $documentId, ReviewPartnerDocument $review): JsonResponse
    {
        $partner = $review(self::actor($request), self::find($id), $documentId, $request->input('status'), $request->input('note'));

        return ApiResponse::data(new ServicePartnerResource($partner, 'admin'));
    }

    /** `POST /admin/partners/{id}/documents` `{ type, label?, attachmentId }` (partners.manage) → 201. */
    public function addDocument(Request $request, string $id, AddPartnerDocument $add): JsonResponse
    {
        $partner = $add(self::actor($request), self::find($id), $request->all());

        return ApiResponse::created(new ServicePartnerResource($partner, 'admin'));
    }

    /** `POST /admin/partners/{id}/notes` `{ text }` (partners.view) → 204. */
    /** `GET /admin/partners/{id}/login` → `{ email, status, lastActiveAt } | null` (partners.manage). */
    public function login(string $id): JsonResponse
    {
        return ApiResponse::data(SetPartnerLogin::view(SetPartnerLogin::loginOf(self::find($id))));
    }

    /** `PUT /admin/partners/{id}/login` `{ email, password }` → the login view (partners.manage). */
    public function setLogin(Request $request, string $id, SetPartnerLogin $set): JsonResponse
    {
        return ApiResponse::data(SetPartnerLogin::view($set(self::actor($request), self::find($id), $request->all())));
    }

    public function addNote(Request $request, string $id, AddPartnerNote $add): JsonResponse
    {
        $add(self::actor($request), self::find($id), $request->input('text'));

        return ApiResponse::noContent();
    }

    private static function find(string $id): ServicePartner
    {
        $partner = strlen($id) === 26 ? ServicePartner::query()->find($id) : null;
        abort_if($partner === null, 404, 'Partner not found.');

        return $partner;
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
