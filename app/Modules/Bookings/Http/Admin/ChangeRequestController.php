<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Admin;

use App\Modules\Bookings\Actions\Admin\DecideChangeRequest;
use App\Modules\Bookings\Actions\Admin\StartChangeRequestReview;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff review of customer booking change requests, `/api/v1/admin/booking-change-requests` (M3 spec § 4.3). */
final class ChangeRequestController
{
    /** `GET /admin/booking-change-requests` → `Page<ChangeRequestRow>`. */
    public function index(Request $request, ChangeRequestList $list): JsonResponse
    {
        [$page, $rows] = $list->paginate(ListQuery::from($request), BookingController::viewer($request));

        return new JsonResponse(['data' => $rows, 'meta' => ApiResponse::meta($page)]);
    }

    public function startReview(Request $request, string $id, StartChangeRequestReview $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function decision(Request $request, string $id, DecideChangeRequest $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }
}
