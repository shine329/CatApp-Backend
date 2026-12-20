<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Admin;

use App\Modules\Bookings\Actions\Admin\AskPartnerToConfirm;
use App\Modules\Bookings\Actions\Admin\ChangeBookingStatus;
use App\Modules\Bookings\Actions\Admin\ChangeScope;
use App\Modules\Bookings\Actions\Admin\ConfirmBooking;
use App\Modules\Bookings\Actions\Admin\DecideCancellation;
use App\Modules\Bookings\Actions\Admin\RecordFeedback;
use App\Modules\Bookings\Actions\Admin\RecordPartnerAnswer;
use App\Modules\Bookings\Actions\Admin\ReplacePartner;
use App\Modules\Bookings\Actions\Admin\RescheduleBooking;
use App\Modules\Bookings\Actions\Admin\StaffRequestCancellation;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff booking actions, `/api/v1/admin/bookings/{id}/…` (M3 spec § 4.1).
 * Every write needs `If-Unmodified-Since-Version` (the booking's version).
 * Responses are 204 except reschedule (`{warning}`); clients reload the
 * booking detail for the new version.
 */
final class BookingActionController
{
    public function requestPartnerConfirmation(Request $request, string $id, AskPartnerToConfirm $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function partnerAnswer(Request $request, string $id, RecordPartnerAnswer $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function confirm(Request $request, string $id, ConfirmBooking $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function status(Request $request, string $id, ChangeBookingStatus $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function reschedule(Request $request, string $id, RescheduleBooking $action): JsonResponse
    {
        return ApiResponse::data($action($request, $id, BookingController::viewer($request)));
    }

    public function replacePartner(Request $request, string $id, ReplacePartner $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function scope(Request $request, string $id, ChangeScope $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function cancellationRequest(Request $request, string $id, StaffRequestCancellation $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function cancellationDecision(Request $request, string $id, DecideCancellation $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }

    public function review(Request $request, string $id, RecordFeedback $action): JsonResponse
    {
        $action($request, $id, BookingController::viewer($request));

        return ApiResponse::noContent();
    }
}
