<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Actions\LinkCustomerAccount;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Shared\Http\Exceptions\TooManyRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /public/auth/otp/verify`. On success: finds or creates the customer
 * account, records the device, revokes earlier tokens of that device and issues
 * a device-bound Sanctum token that expires after 60 days without use.
 *
 *   unknown challenge → 404; expired, used or replaced → 410;
 *   5 wrong codes → 429; wrong code → 422 on `code`.
 */
final class VerifyCustomerOtp
{
    public function __construct(private readonly LinkCustomerAccount $linkCustomer) {}

    /**
     * @param  array{installationId?: string|null, platform?: string|null, deviceName?: string|null, appVersion?: string|null}  $device
     * @return array{token: string, expiresAt: string, account: CustomerAccount, isNewCustomer: bool}
     */
    public function __invoke(string $challengeId, string $code, array $device): array
    {
        $challenge = OtpChallenge::query()->find($challengeId);
        if ($challenge === null) {
            throw new HttpException(404, 'Not found.');
        }

        if ($challenge->consumed_at !== null || $challenge->expires_at->isPast()) {
            throw new HttpException(410, 'This code has expired. Ask for a new one.');
        }

        /** @var int $max */
        $max = config('catapp.otp.max_attempts');
        if ($challenge->attempts >= $max) {
            throw new TooManyRequests('Too many incorrect codes. Ask for a new one.');
        }

        if (! hash_equals($challenge->code_hash, RequestCustomerOtp::codeHash($challenge->id, $code))) {
            $challenge->increment('attempts');
            throw ValidationException::withMessages(['code' => ['The code is not correct.']]);
        }

        return DB::transaction(function () use ($challenge, $device): array {
            $now = Carbon::now();
            $challenge->forceFill(['consumed_at' => $now])->save();

            $account = CustomerAccount::query()->where('phone_hash', $challenge->phone_hash)->first();
            $isNew = $account === null;
            $account ??= CustomerAccount::query()->create([
                'phone_e164' => $challenge->phone_e164,
                'phone_hash' => $challenge->phone_hash,
                'status' => 'active',
            ]);

            if ($account->status !== 'active') {
                throw new HttpException(403, 'This account is disabled. Contact CatApp support.');
            }

            $account->forceFill(['last_login_at' => $now])->saveQuietly();

            // M1 spec § 4.2: link a staff-created CRM record with the same phone.
            ($this->linkCustomer)($account);

            $installationId = $device['installationId'] ?? null;
            $deviceRow = Device::query()->firstOrNew([
                'owner_type' => $account->getMorphClass(),
                'owner_id' => $account->id,
                'installation_id' => $installationId !== null && $installationId !== '' ? $installationId : 'generated-'.Str::ulid(),
            ]);
            $deviceRow->fill([
                'platform' => $device['platform'] ?? $deviceRow->platform ?? 'unknown',
                'device_name' => $device['deviceName'] ?? $deviceRow->device_name,
                'app_version' => $device['appVersion'] ?? $deviceRow->app_version,
                'last_seen_at' => $now,
                'revoked_at' => null,
            ])->save();

            // One live token per device.
            PersonalAccessToken::query()->where('device_id', $deviceRow->id)->delete();

            /** @var int $days */
            $days = config('catapp.customer_tokens.ttl_days');
            $expiresAt = $now->copy()->addDays($days);
            $newToken = $account->createToken('mobile', ['customer'], $expiresAt);
            /** @var PersonalAccessToken $tokenRow */
            $tokenRow = $newToken->accessToken;
            $tokenRow->forceFill(['device_id' => $deviceRow->id])->save();

            Audit::record(
                $isNew ? 'customer.account_created' : 'customer.signed_in',
                $account,
                after: ['deviceId' => $deviceRow->id, 'platform' => $deviceRow->platform],
                actor: $account,
            );

            return [
                'token' => $newToken->plainTextToken,
                'expiresAt' => $expiresAt->toIso8601ZuluString(),
                'account' => $account,
                'isNewCustomer' => $isNew,
            ];
        });
    }
}
