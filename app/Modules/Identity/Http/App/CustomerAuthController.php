<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\App;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Actions\RegisterDevice;
use App\Modules\Identity\Actions\RequestCustomerOtp;
use App\Modules\Identity\Actions\VerifyCustomerOtp;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Support\PhoneNumber;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Customer phone-OTP sign-in and device registration (design § 5.3). */
final class CustomerAuthController
{
    public function requestOtp(Request $request, RequestCustomerOtp $action): JsonResponse
    {
        $input = $request->validate([
            'countryCode' => ['required', 'string', 'max:5'],
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $challenge = $action(PhoneNumber::toE164($input['countryCode'], $input['phone']), $request->ip());

        $data = [
            'challengeId' => $challenge->id,
            'expiresAt' => $challenge->expires_at->toIso8601ZuluString(),
            'resendAvailableAt' => $challenge->resend_at->toIso8601ZuluString(),
        ];

        // Test servers only: never with a real SMS driver or in production.
        if (config('catapp.otp.show_code') === true
            && config('catapp.sms.driver') === 'log'
            && ! app()->environment('production')) {
            $data['devCode'] = $challenge->plainCode;
        }

        return ApiResponse::created($data);
    }

    public function verifyOtp(Request $request, VerifyCustomerOtp $action): JsonResponse
    {
        $input = $request->validate([
            'challengeId' => ['required', 'string', 'max:64'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'installationId' => ['sometimes', 'nullable', 'string', 'max:128'],
            'platform' => ['sometimes', 'nullable', Rule::in(Device::PLATFORMS)],
            'deviceName' => ['sometimes', 'nullable', 'string', 'max:120'],
            'appVersion' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        $result = $action($input['challengeId'], $input['code'], $input);

        return ApiResponse::data([
            'token' => $result['token'],
            'expiresAt' => $result['expiresAt'],
            'customer' => (new CustomerAccountResource($result['account']))->toArray($request),
            'isNewCustomer' => $result['isNewCustomer'],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $token = $account->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            Audit::record('customer.signed_out', $account, after: ['deviceId' => $token->device_id]);
            if ($token->device_id !== null) {
                // No phone alerts after signing out.
                Device::query()->whereKey($token->device_id)->update(['fcm_token' => null]);
            }
            $token->delete();
        }

        return ApiResponse::noContent();
    }

    public function registerDevice(Request $request, RegisterDevice $action): JsonResponse
    {
        $input = $request->validate([
            'fcmToken' => ['required', 'string', 'max:4096'],
            'platform' => ['required', Rule::in(Device::PLATFORMS)],
            'installationId' => ['sometimes', 'nullable', 'string', 'max:128'],
            'appVersion' => ['sometimes', 'nullable', 'string', 'max:32'],
            'deviceName' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $account = $this->account($request);
        $token = $account->currentAccessToken();
        $result = $action($account, $token instanceof PersonalAccessToken ? $token : null, [
            'fcmToken' => (string) $input['fcmToken'],
            'platform' => (string) $input['platform'],
            'installationId' => $input['installationId'] ?? null,
            'appVersion' => $input['appVersion'] ?? null,
            'deviceName' => $input['deviceName'] ?? null,
        ]);

        return ApiResponse::data(new DeviceResource($result['device']), $result['created'] ? 201 : 200);
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
