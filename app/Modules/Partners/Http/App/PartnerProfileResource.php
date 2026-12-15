<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\App;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerPortfolioItem;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe partner profile (mobile `partner.dart`, spec § 5.7). Built
 * from an allow-list: never phone, email, address, documents, bank details,
 * commission, capacity, notes or the reference.
 *
 * @property ServicePartner $resource
 */
final class PartnerProfileResource extends JsonResource
{
    public const RELATIONS = ['services', 'packages', 'portfolio'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;
        $p->loadMissing(self::RELATIONS);

        $portfolio = $p->portfolio->map(fn (PartnerPortfolioItem $i): array => array_filter([
            'imageUrl' => PublicImage::present($i->image_url),
            'caption' => $i->caption,
        ], fn ($v) => $v !== null))->values()->all();

        return array_filter([
            'id' => $p->id,
            'businessName' => $p->business_name,
            'logoUrl' => null,
            'coverImageUrl' => $portfolio[0]['imageUrl'] ?? '',
            'serviceCategoryIds' => $p->services->map(fn (PartnerService $s): string => $s->service_category_id)->values()->all(),
            'locations' => $p->locations(),
            'description' => $p->description,
            'verification' => 'verified',
            'yearsOfExperience' => $p->years_of_experience,
            'portfolio' => $portfolio,
            'packages' => $p->packages->map(fn (PartnerPackage $k): array => array_filter([
                'name' => $k->name,
                'description' => $k->description,
                'startingPrice' => $k->starting_price,
            ], fn ($v) => $v !== null))->values()->all(),
            'reviews' => [],
            'highlights' => [],
        ], fn ($v, $k) => $v !== null || $k === 'logoUrl', ARRAY_FILTER_USE_BOTH);
    }
}
