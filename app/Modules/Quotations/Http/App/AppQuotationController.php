<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\App;

use App\Modules\Bookings\Http\App\AppBookingPresenter;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Quotations\Actions\App\AcceptQuotation;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Customer quotations, `/api/v1/app` (M3b § A3). Owner only: another
 * customer's service request → 404 "Service request not found.", quotation
 * → 404 "Quotation not found.".
 */
final class AppQuotationController
{
    public function __construct(private readonly AppEventAccess $access) {}

    /**
     * `GET /app/service-requests/{id}/quotations`: the customer-visible
     * quotations plus the one the customer accepted, price ascending.
     */
    public function index(Request $request, string $id): JsonResponse
    {
        $customer = $this->customer($this->account($request));
        $sr = strlen($id) === 26 ? ServiceRequest::query()->find(strtolower($id)) : null;
        $event = $sr !== null ? Event::query()->whereKey($sr->event_id)->where('customer_id', $customer->id)->first() : null;
        if ($sr === null || $event === null) {
            throw new HttpException(404, ServiceRequest::NOT_FOUND);
        }
        if ($event->is_draft) {
            return ApiResponse::data([]);
        }

        $quotations = Quotation::query()
            ->where('service_request_id', $sr->id)
            ->where('current_version', '>', 0)
            ->orderBy('id')
            ->get();
        $reasons = CustomerVisibility::reasons($quotations);
        $accepted = array_flip(array_map('strval', DB::table('accepted_lines')
            ->where('service_request_id', $sr->id)->where('source', 'quotation')->whereNull('released_at')
            ->pluck('quotation_id')->all()));
        $shown = $quotations->filter(fn (Quotation $q): bool => $reasons[$q->id] === CustomerVisibility::VISIBLE || isset($accepted[$q->id]))->values();

        $rows = AppQuotationPresenter::many($shown);
        usort($rows, fn (array $a, array $b): int => [$a['price'] ?? PHP_INT_MAX, $a['reference']] <=> [$b['price'] ?? PHP_INT_MAX, $b['reference']]);

        return ApiResponse::data($rows);
    }

    /** `GET /app/quotations/{id}`: visible, accepted by this customer, or once shown to them; else 404. */
    public function show(Request $request, string $id): JsonResponse
    {
        $customer = $this->customer($this->account($request));
        $q = $this->find($customer, $id);
        if ($q->customer_first_shown_at === null
            && CustomerVisibility::acceptance($q->id) === null
            && ! CustomerVisibility::isVisible($q)) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }

        return ApiResponse::data(AppQuotationPresenter::one($q));
    }

    /** `POST /app/quotations/{id}/accept` `{version, optionalIds?}` → `{booking}`. */
    public function accept(Request $request, string $id, AcceptQuotation $accept): JsonResponse
    {
        $account = $this->account($request);
        $customer = $this->customer($account);
        $q = $this->find($customer, $id);
        $booking = $accept($account, $customer, $q->id, $request->json('version'), $request->json('optionalIds'));

        return ApiResponse::data(['booking' => AppBookingPresenter::booking($booking)]);
    }

    private function find(Customer $customer, string $id): Quotation
    {
        $q = strlen($id) === 26 ? Quotation::query()->find(strtolower($id)) : null;
        if ($q === null || $q->current_version < 1
            || ! Event::query()->whereKey($q->event_id)->where('customer_id', $customer->id)->where('is_draft', false)->exists()) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }

        return $q;
    }

    private function customer(CustomerAccount $account): Customer
    {
        return $this->access->customer($account) ?? throw new HttpException(404, Quotation::NOT_FOUND);
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
