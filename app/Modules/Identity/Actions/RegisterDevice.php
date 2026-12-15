<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\PersonalAccessToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `POST /app/devices` (design § 5.3, § 14 #9): stores the FCM token on the
 * device the current bearer token is bound to. A push token can belong to one
 * device only, so it is removed from any other device first.
 */
final class RegisterDevice
{
    /**
     * @param  array{fcmToken: string, platform: string, installationId?: string|null, appVersion?: string|null, deviceName?: string|null}  $input
     * @return array{device: Device, created: bool}
     */
    public function __invoke(CustomerAccount $account, ?PersonalAccessToken $token, array $input): array
    {
        return DB::transaction(function () use ($account, $token, $input): array {
            $device = $token?->device_id !== null ? Device::query()->find($token->device_id) : null;
            $created = false;

            if ($device === null) {
                $installationId = $input['installationId'] ?? null;
                if ($installationId === null || $installationId === '') {
                    throw ValidationException::withMessages(['installationId' => ['The installation id is required.']]);
                }
                $device = Device::query()->firstOrNew([
                    'owner_type' => $account->getMorphClass(),
                    'owner_id' => $account->id,
                    'installation_id' => $installationId,
                ]);
                $created = ! $device->exists;
            }

            Device::query()
                ->where('fcm_token', $input['fcmToken'])
                ->when($device->exists, fn ($q) => $q->whereKeyNot($device->id))
                ->update(['fcm_token' => null]);

            $device->fill([
                'platform' => $input['platform'],
                'fcm_token' => $input['fcmToken'],
                'app_version' => $input['appVersion'] ?? $device->app_version,
                'device_name' => $input['deviceName'] ?? $device->device_name,
                'last_seen_at' => Carbon::now(),
            ])->save();

            if ($token !== null && $token->device_id === null) {
                $token->forceFill(['device_id' => $device->id])->save();
            }

            return ['device' => $device, 'created' => $created];
        });
    }
}
