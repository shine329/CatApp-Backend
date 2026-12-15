<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\App;

use App\Modules\Customers\Actions\LinkCustomerAccount;
use App\Modules\Customers\Actions\UpdateCustomerProfile;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `GET` / `PUT /api/v1/app/me` (M1 spec § 4.4). */
final class ProfileController
{
    /**
     * Returns the profile of the linked CRM record. Linking by phone hash is
     * retried here (idempotent) for accounts that signed in before their record
     * was created; nothing is created on a read.
     */
    public function show(Request $request, LinkCustomerAccount $link): JsonResponse
    {
        $account = $this->account($request);
        $customer = $link($account);
        $customer?->load('addresses');

        return ApiResponse::data(new CustomerProfileResource($account, $customer));
    }

    public function update(Request $request, UpdateCustomerProfile $update): JsonResponse
    {
        $account = $this->account($request);
        $customer = $update($account, $request->only([
            'fullName', 'email', 'city', 'language', 'photoUrl', 'addresses', 'notificationPreferences',
        ]));

        return ApiResponse::data(new CustomerProfileResource($account, $customer->load('addresses')));
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
