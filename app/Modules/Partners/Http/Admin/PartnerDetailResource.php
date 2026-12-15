<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `PartnerDetail` (spec § 5.3). Invitations and quotations arrive in
 * M2, bookings/reviews/settlements in M3, tickets in M4: `[]` until then.
 * `users[].title` carries the user's status, as the mock does (§ 11 C10).
 *
 * @property ServicePartner $resource
 */
final class PartnerDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;

        return [
            'partner' => (new ServicePartnerResource($p, 'admin'))->toArray($request),
            'stats' => [
                'requests' => 0,
                'quotes' => 0,
                'responseRate' => null,
                'avgResponseHours' => null,
                'bookings' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'conversion' => null,
            ],
            'invitations' => [],
            'quotations' => [],
            'bookings' => [],
            'reviews' => [],
            'availability' => PartnerAvailability::query()
                ->where('partner_id', $p->id)
                ->orderBy('date')
                ->get()
                ->map(fn (PartnerAvailability $a): array => $a->toApi())
                ->values()
                ->all(),
            'settlements' => [],
            'tickets' => [],
            'activity' => PartnerActivity::forPartner($p, 100),
            'users' => User::query()
                ->where('partner_id', $p->id)
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'avatar_color', 'status'])
                ->map(fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'avatarColor' => $u->avatar_color,
                    'title' => $u->status->value,
                ])
                ->values()
                ->all(),
        ];
    }
}
