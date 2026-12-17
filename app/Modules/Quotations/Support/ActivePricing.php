<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;

/**
 * The quotation's active pricing decision (mock `activePricing`), or null.
 * Frozen signature (spec § 11.2).
 */
final class ActivePricing
{
    public static function for(Quotation $q): ?PricingDecision
    {
        // Owner: WP-B replaces this body (WP0 ships the obvious query so
        // other packages see real data before WP-B lands).
        return PricingDecision::query()
            ->where('quotation_id', $q->id)
            ->where('status', PricingStatus::Active->value)
            ->first();
    }
}
