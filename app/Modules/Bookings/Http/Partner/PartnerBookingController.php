<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Partner;

use App\Modules\Bookings\Actions\Partner\ConfirmAvailability;
use App\Modules\Bookings\Actions\Partner\PartnerBookingWrite;
use App\Modules\Bookings\Actions\Partner\ReportProgress;
use App\Modules\Bookings\Actions\Partner\RequestScheduleChange;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner workspace bookings, `/api/v1/partner/bookings` (M3 spec § 4.2,
 * digest § 10.2). Always scoped to the signed-in user's partner; another
 * partner's booking is 404 "Booking not found.". Writes return 204 and need
 * `If-Unmodified-Since-Version`.
 */
final class PartnerBookingController
{
    /** Safety cap on the (unpaginated) list. */
    public const MAX_ROWS = 500;

    /** `GET /partner/bookings?filter=upcoming|past|all` (default `all`) → partner `BookingRow[]`. */
    public function index(Request $request): JsonResponse
    {
        $partner = PartnerBookingWrite::partner(self::user($request));
        $filter = $request->query('filter', 'all');
        if (! is_string($filter) || ! in_array($filter, PartnerBookingQuery::FILTERS, true)) {
            throw Errors::invalid(['filter' => ['Choose upcoming, past or all']]);
        }

        return ApiResponse::data(PartnerBookingPresenter::rows(PartnerBookingQuery::for($partner->id, $filter)->limit(self::MAX_ROWS)->get()));
    }

    /** `GET /partner/bookings/{id}` → partner `BookingDetail`. */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = self::user($request);
        PartnerBookingWrite::partner($user);

        return ApiResponse::data(PartnerBookingPresenter::detail(BookingAccess::forPartner($user, $id)));
    }

    /** `POST /partner/bookings/{id}/confirm` `{available, note?}` → 204. */
    public function confirm(Request $request, string $id, ConfirmAvailability $confirm): JsonResponse
    {
        $confirm($id, $request->input('available'), $request->input('note'), $request, self::user($request));

        return ApiResponse::noContent();
    }

    /** `POST /partner/bookings/{id}/progress` `{status, note?}` → 204. */
    public function progress(Request $request, string $id, ReportProgress $progress): JsonResponse
    {
        $progress($id, $request->input('status'), $request->input('note'), $request, self::user($request));

        return ApiResponse::noContent();
    }

    /** `POST /partner/bookings/{id}/schedule-change` `{message}` → 204. */
    public function scheduleChange(Request $request, string $id, RequestScheduleChange $change): JsonResponse
    {
        $change($id, $request->input('message'), $request, self::user($request));

        return ApiResponse::noContent();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
