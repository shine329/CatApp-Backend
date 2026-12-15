<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\App;

use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in customer as the app sees it. Built from an allow-list
 * (design § 4); the full profile (name, email, city) arrives with M1's
 * `customers` record.
 *
 * @property CustomerAccount $resource
 */
final class CustomerAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $a = $this->resource;

        return [
            'id' => $a->id,
            'phone' => $a->phone_e164,
            'status' => $a->status,
            'createdAt' => $a->created_at?->toIso8601ZuluString(),
        ];
    }
}
