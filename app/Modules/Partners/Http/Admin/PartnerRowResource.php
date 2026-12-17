<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `PartnerRow` (spec § 5.2). Booking and quotation figures are M2/M3:
 * `activeBookings 0`, `responseRate`/`avgResponseHours` null.
 *
 * @property ServicePartner $resource
 */
final class PartnerRowResource extends JsonResource
{
    /** Distance from the list's `nearLat`/`nearLng` point, when given. */
    public ?float $distanceKm = null;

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
            'activeBookings' => 0,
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
