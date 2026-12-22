<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Integration;

use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;

/**
 * What the app's event views need from quotations (M3b § A5), read by the
 * Events `AppEventPresenter`: how many customer-visible quotations each
 * service request has.
 */
final class CustomerQuotations
{
    /** @return array<string, int> service request id => customer-visible quotations (only ids with at least one) */
    public static function visibleCountsByServiceRequest(string $eventId, ?string $today = null): array
    {
        $quotations = Quotation::query()
            ->where('event_id', $eventId)
            ->where('status', QuotationStatus::Approved->value)
            ->get();
        $reasons = CustomerVisibility::reasons($quotations, $today);

        $out = [];
        foreach ($quotations as $q) {
            if ($reasons[$q->id] === CustomerVisibility::VISIBLE) {
                $out[$q->service_request_id] = ($out[$q->service_request_id] ?? 0) + 1;
            }
        }

        return $out;
    }
}
