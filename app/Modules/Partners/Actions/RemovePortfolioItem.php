<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Models\PartnerPortfolioItem;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Facades\DB;

/** `DELETE /partner/portfolio/{id}`: another partner's or an unknown id → 404. */
final class RemovePortfolioItem
{
    public function __invoke(ServicePartner $partner, string $itemId): void
    {
        DB::transaction(function () use ($partner, $itemId): void {
            /** @var ServicePartner $p */
            $p = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            $deleted = PartnerPortfolioItem::query()->where('partner_id', $p->id)->whereKey($itemId)->delete();
            if ($deleted === 0) {
                HttpError::throw(404, 'Portfolio item not found.');
            }
            $p->touch();

            Audit::record('partner.portfolio_removed', $p, before: ['portfolioItemId' => $itemId], entityLabel: $p->reference);
        });
    }
}
