<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\Partner;

use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Actions\Partner\DuplicateQuotation;
use App\Modules\Quotations\Actions\Partner\RespondToRequest;
use App\Modules\Quotations\Actions\Partner\SaveDraft;
use App\Modules\Quotations\Actions\Partner\SubmitQuotation;
use App\Modules\Quotations\Actions\Partner\ViewRequest;
use App\Modules\Quotations\Actions\Partner\WithdrawQuotation;
use App\Modules\Quotations\Queries\PartnerWorkspace;
use App\Modules\Quotations\Support\PartnerScope;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Partner workspace: overview, requests and quotations (`/partner`, spec § 4.3). */
final class PartnerQuotationController
{
    /** `GET /partner/overview` */
    public function overview(Request $request, PartnerWorkspace $workspace): JsonResponse
    {
        return ApiResponse::data($workspace->overview(PartnerScope::partner(self::actor($request))));
    }

    /** `GET /partner/requests?filter=new|open|all` */
    public function requests(Request $request, PartnerWorkspace $workspace): JsonResponse
    {
        $filter = $request->query('filter');

        return ApiResponse::data($workspace->requests(PartnerScope::partner(self::actor($request)), is_string($filter) ? $filter : null));
    }

    /** `GET /partner/requests/{id}` — marks the request viewed. */
    public function request(Request $request, string $id, ViewRequest $view): JsonResponse
    {
        return ApiResponse::data($view($id, self::actor($request)));
    }

    /** `POST /partner/requests/{id}/respond` → 204 */
    public function respond(Request $request, string $id, RespondToRequest $respond): JsonResponse
    {
        /** @var array<string, mixed> $body */
        $body = $request->all();
        $respond($id, $body, self::actor($request));

        return ApiResponse::noContent();
    }

    /** `POST /partner/requests/{id}/quotations` → 201 (new) or 200 (saved the existing main draft). */
    public function createDraft(Request $request, string $id, SaveDraft $save): JsonResponse
    {
        $result = $save->create($id, $request->json()->all(), self::actor($request));
        $view = PartnerScope::view($result['quotation']);

        return $result['created'] ? ApiResponse::created($view) : ApiResponse::data($view);
    }

    /** `PUT /partner/quotations/{id}/draft` — optional If-Unmodified-Since-Version. */
    public function saveDraft(Request $request, string $id, SaveDraft $save): JsonResponse
    {
        $q = $save->save($id, $request->json()->all(), $request, self::actor($request));

        return ApiResponse::data(PartnerScope::view($q));
    }

    /** `GET /partner/quotations?filter=draft|review|revision|approved|closed` */
    public function quotations(Request $request, PartnerWorkspace $workspace): JsonResponse
    {
        $filter = $request->query('filter');

        return ApiResponse::data($workspace->quotations(PartnerScope::partner(self::actor($request)), is_string($filter) ? $filter : null));
    }

    /** `GET /partner/quotations/{id}` */
    public function quotation(Request $request, string $id): JsonResponse
    {
        $actor = self::actor($request);
        PartnerScope::partner($actor);

        return ApiResponse::data(PartnerScope::view(PartnerScope::quotation($id, $actor)));
    }

    /** `POST /partner/quotations/{id}/submit` `{reason?}` (Idempotency-Key required) */
    public function submit(Request $request, string $id, SubmitQuotation $submit): JsonResponse
    {
        return ApiResponse::data(PartnerScope::view($submit($id, $request->input('reason'), self::actor($request))));
    }

    /** `POST /partner/quotations/{id}/duplicate` → 201 */
    public function duplicate(Request $request, string $id, DuplicateQuotation $duplicate): JsonResponse
    {
        return ApiResponse::created(PartnerScope::view($duplicate($id, self::actor($request))));
    }

    /** `POST /partner/quotations/{id}/withdraw` `{reason}` → 204 */
    public function withdraw(Request $request, string $id, WithdrawQuotation $withdraw): JsonResponse
    {
        $withdraw($id, $request->input('reason'), self::actor($request));

        return ApiResponse::noContent();
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
