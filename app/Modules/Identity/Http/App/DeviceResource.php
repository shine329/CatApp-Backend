<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\App;

use App\Modules\Identity\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Device $resource */
final class DeviceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $d = $this->resource;

        return [
            'id' => $d->id,
            'installationId' => $d->installation_id,
            'platform' => $d->platform,
            'deviceName' => $d->device_name,
            'appVersion' => $d->app_version,
            'pushEnabled' => $d->fcm_token !== null,
            'lastSeenAt' => $d->last_seen_at?->toIso8601ZuluString(),
        ];
    }
}
