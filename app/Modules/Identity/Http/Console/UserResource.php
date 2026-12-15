<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Console;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `User` (catapp-admin `core/models/people.ts`).
 *
 * @property User $resource
 */
final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $u = $this->resource;

        return array_filter([
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'title' => $u->title,
            'roles' => $u->roles()->orderBy('key')->pluck('key')->all(),
            'extraPermissions' => $u->extraPermissions(),
            'status' => $u->status->value,
            'workspace' => $u->workspace->value,
            'partnerId' => $u->partner_id,
            'avatarColor' => $u->avatar_color,
            'mfaEnabled' => $u->mfaEnabled(),
            'version' => $u->version,
            'createdAt' => $u->created_at?->toIso8601ZuluString(),
            'lastActiveAt' => $u->last_active_at?->toIso8601ZuluString(),
        ], fn ($v) => $v !== null);
    }
}
