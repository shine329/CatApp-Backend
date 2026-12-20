<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Support\PartnerStats;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `PartnerRow` (spec § 5.2). `activeBookings` = the partner's bookings
 * not cancelled or completed (`PartnerStats` `active`, M3); set
 * `$activeBookings` to pass a preloaded figure (`PartnerStats::forMany`),
 * else it is counted per row. `responseRate`/`avgResponseHours` null.
 *
 * @property ServicePartner $resource
 */
final class PartnerRowResource extends JsonResource
{
    /** Distance from the list's `nearLat`/`nearLng` point, when given. */
    public ?float $distanceKm = null;

    /** Preloaded active booking count; counted when null. */
    public ?int $activeBookings = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;

        return [
            'id' => $p->id,
            'reference' => $p->reference,
            'businessName' => $p->business_name,
            'serviceCategoryIds' => $p->services->map(fn (PartnerService $s): string => $s->service_category_id)->values()->all(),
            'contactName' => $p->contact_name,
            'city' => $p->city,
            'coverage' => implode(', ', $p->locations()),
            'verification' => $p->verification_status->value,
            'accountStatus' => $p->account_status->value,
            'activeBookings' => $this->activeBookings ?? PartnerStats::for($p->id)['active'],
            'responseRate' => null,
            'avgResponseHours' => null,
            'rating' => $p->rating_avg !== null ? (float) $p->rating_avg : null,
            'reviewCount' => $p->rating_count,
            'logoColor' => $p->logo_color,
            'dailyCapacity' => $p->daily_capacity,
            'location' => $p->locationApi(),
            'distanceKm' => $this->distanceKm,
        ];
    }
}
