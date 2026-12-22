<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\Admin;

use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Actions\Admin\AddNegotiationNote;
use App\Modules\Quotations\Actions\Admin\ApproveQuotation;
use App\Modules\Quotations\Actions\Admin\DecideOverride;
use App\Modules\Quotations\Actions\Admin\RecordNegotiatedVersion;
use App\Modules\Quotations\Actions\Admin\RejectQuotation;
use App\Modules\Quotations\Actions\Admin\RequestRevision;
use App\Modules\Quotations\Actions\Admin\SetCustomerPrice;
use App\Modules\Quotations\Actions\Admin\SetCustomerVisibility;
use App\Modules\Quotations\Actions\Admin\StartReview;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Queries\QuotationList;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Modules\Quotations\Support\QuotationDetails;
use App\Modules\Quotations\Support\QuotationSummaries;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff quotation review, `/api/v1/admin/quotations` and the comparison (spec § 4.4). */
final class QuotationController
{
    /** `GET /admin/quotations` — paginated `QuotationRow`. */
    public function index(Request $request, QuotationList $list): JsonResponse
    {
        $page = $list->paginate(ListQuery::from($request), self::viewer($request));
        /** @var list<Quotation> $items */
        $items = $page->items();
        $summaries = QuotationSummaries::many($items);
        $visibility = CustomerVisibility::reasons($items);

        $rows = [];
        foreach ($items as $i => $q) {
            /** @var Event $e */
            $e = $q->event;
            $rows[] = array_filter([
                ...$summaries[$i],
                'eventId' => $e->id,
                'eventReference' => $e->reference ?? '',
                'eventName' => $e->name,
                'eventDate' => $e->dateString(),
                'executive' => UserRef::of($e->executive),
                'customerVisible' => ($visibility[$q->id] ?? null) === CustomerVisibility::VISIBLE,
            ], fn ($v) => $v !== null);
        }

        return new JsonResponse(['data' => $rows, 'meta' => ApiResponse::meta($page)]);
    }

    /** `GET /admin/quotations/{id}` — `QuotationDetail`. */
    public function show(Request $request, string $id, StaffQuotations $quotations): JsonResponse
    {
        $viewer = self::viewer($request);

        return ApiResponse::data(QuotationDetails::detail($quotations->find($id, $viewer), $viewer));
    }

    /** `GET /admin/service-requests/{id}/comparison` */
    public function comparison(Request $request, string $id, EventVisibility $visibility): JsonResponse
    {
        $viewer = self::viewer($request);
        $sr = $visibility->findServiceRequestOrFail($id, $viewer);
        $event = $visibility->findOrFail($sr->event_id, $viewer);

        return ApiResponse::data(QuotationDetails::comparison($sr, $event, $viewer));
    }

    public function review(Request $request, string $id, StartReview $review): JsonResponse
    {
        $review($id, self::viewer($request));

        return ApiResponse::noContent();
    }

    public function requestRevision(Request $request, string $id, RequestRevision $revision): JsonResponse
    {
        $revision($id, $request->input('message'), $request->input('lineComments'), self::viewer($request));

        return ApiResponse::noContent();
    }

    public function approve(Request $request, string $id, ApproveQuotation $approve): JsonResponse
    {
        $approve($id, $request->json('version'), $request->input('note'), self::viewer($request));

        return ApiResponse::noContent();
    }

    public function reject(Request $request, string $id, RejectQuotation $reject): JsonResponse
    {
        $reject($id, $request->input('reason'), self::viewer($request));

        return ApiResponse::noContent();
    }

    public function negotiationNote(Request $request, string $id, AddNegotiationNote $add): JsonResponse
    {
        $add($id, $request->input('note'), self::viewer($request));

        return ApiResponse::noContent();
    }

    public function negotiatedVersion(Request $request, string $id, RecordNegotiatedVersion $record): JsonResponse
    {
        $record($id, $request->json('content'), $request->input('reason'), $request->json('partnerAgreed'), self::viewer($request));

        return ApiResponse::noContent();
    }

    public function pricing(Request $request, string $id, SetCustomerPrice $set): JsonResponse
    {
        return ApiResponse::data($set($id, $request->json('customerPrice'), $request->input('reason'), self::viewer($request)));
    }

    /** `POST /admin/quotations/{id}/customer-visibility` `{visible, reason?}` → `{customerVisibility, version}` (M3b § A1). */
    public function customerVisibility(Request $request, string $id, SetCustomerVisibility $set): JsonResponse
    {
        $q = $set($request, $id, self::viewer($request));

        return ApiResponse::data(['customerVisibility' => CustomerVisibility::block($q), 'version' => $q->version]);
    }

    public function decideOverride(Request $request, string $id, string $pricingId, DecideOverride $decide): JsonResponse
    {
        $decide($id, $pricingId, $request->json('approve'), $request->input('note'), self::viewer($request));

        return ApiResponse::noContent();
    }

    private static function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
