<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Partner;

use App\Modules\Partners\Http\Admin\ServicePartnerResource;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The partner's own `ServicePartner` on `/partner/profile` (spec § 5.5, mock
 * `ownProfile`): the staff shape with `internalNotes: []`; the commission
 * agreement is included, as in the mock. Attachment URLs use `/partner/files`.
 *
 * @property ServicePartner $resource
 */
final class OwnProfileResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return (new ServicePartnerResource($this->resource, 'partner'))->toArray($request);
    }
}
