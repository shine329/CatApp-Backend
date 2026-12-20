<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\App;

use App\Modules\Bookings\Actions\App\SaveReview;
use App\Modules\Bookings\Actions\App\SubmitChangeRequest;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\Review;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer bookings and reviews, `/api/v1/app` (M3 spec § 5). Reading needs
 * event access (owner-only today, so every reader is the owner); change
 * requests and reviews are owner-only. A booking outside the customer's
 * events is `404 "Booking not found."`.
 */
final class AppBookingController
{
    public function __construct(private readonly AppEventAccess $access) {}

    /** `GET /app/events/{id}/bookings`: every booking of the event (cancelled included), oldest first. */
    public function index(Request $request, string $id): JsonResponse
    {
        $account = $this->account($request);
        $event = $this->access->findOrFail($account, $id);
        $customer = $this->access->owner($account);
        if ($event->is_draft) {
            return ApiResponse::data([]);
        }
        $bookings = Booking::query()->where('event_id', $event->id)->orderBy('created_at')->orderBy('reference')->get();

        return ApiResponse::data(AppBookingPresenter::bookings($bookings, owner: $event->customer_id === $customer->id));
    }

    /** `GET /app/bookings/{id}`. */
    public function show(Request $request, string $id): JsonResponse
    {
        $customer = $this->customer($this->account($request));
        $booking = BookingAccess::forCustomer($customer, $id, ownerOnly: false);

        return ApiResponse::data(AppBookingPresenter::booking($booking, owner: $booking->customer_id === $customer->id));
    }

    /** `POST /app/bookings/{id}/change-requests` `{type, message}` → the updated `Booking`. */
    public function changeRequest(Request $request, string $id, SubmitChangeRequest $submit): JsonResponse
    {
        $account = $this->account($request);
        $booking = $submit($request, $account, $this->customer($account), $id);

        return ApiResponse::data(AppBookingPresenter::booking($booking));
    }

    /** `GET /app/bookings/{id}/review` → `Review` or `{data: null}`. */
    public function review(Request $request, string $id): JsonResponse
    {
        $customer = $this->customer($this->account($request));
        $booking = BookingAccess::forCustomer($customer, $id, ownerOnly: true);
        $review = Review::query()->where('booking_id', $booking->id)->first();

        return ApiResponse::data($review !== null ? AppBookingPresenter::review($review) : null);
    }

    /** `PUT /app/bookings/{id}/review` → the saved `Review`. */
    public function saveReview(Request $request, string $id, SaveReview $save): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::data(AppBookingPresenter::review($save($request, $account, $this->customer($account), $id)));
    }

    private function customer(CustomerAccount $account): Customer
    {
        return $this->access->customer($account) ?? throw BookingAccess::notFound();
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
