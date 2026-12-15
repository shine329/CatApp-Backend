<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Console;

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Console `AuthContext` (catapp-admin `core/models/views.ts`). Partner users
 * also get `partner: { id, businessName, verification, accountStatus }`; the
 * key is absent for internal users (spec § 5.6).
 *
 * @property User $resource
 */
final class AuthContextResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        $permissions = $user->effectivePermissions();

        $partner = $user->isPartnerUser() && $user->partner_id !== null
            ? ServicePartner::query()->find($user->partner_id)
            : null;

        $workspaces = [];
        if ($user->workspace === Workspace::Internal) {
            $workspaces[] = Workspace::Internal->value;
        }
        if ($user->workspace === Workspace::Partner && $partner !== null && in_array(Permissions::PARTNER_PORTAL, $permissions, true)) {
            $workspaces[] = Workspace::Partner->value;
        }

        /** @var int $lifetime */
        $lifetime = config('session.lifetime');

        $context = [
            'user' => (new UserResource($user))->toArray($request),
            'permissions' => $permissions,
            'workspaces' => $workspaces,
        ];
        if ($partner !== null) {
            $context['partner'] = [
                'id' => $partner->id,
                'businessName' => $partner->business_name,
                'verification' => $partner->verification_status->value,
                'accountStatus' => $partner->account_status->value,
            ];
        }
        $context['sessionExpiresAt'] = Carbon::now()->addMinutes($lifetime)->toIso8601ZuluString();

        return $context;
    }
}
