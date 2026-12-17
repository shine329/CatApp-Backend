<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationVersionKind;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationVersion;
use App\Shared\Money\QuotationCalculator;

/**
 * Appends an immutable `quotation_versions` row (spec § 1.2): `total` is the
 * base total without optional extras; the other money columns are computed
 * for reports. Bumps `quotations.current_version`; the caller saves `$q`.
 */
final class QuotationVersions
{
    /** @param array<string, mixed> $content */
    public static function append(Quotation $q, array $content, QuotationVersionKind $kind, User $author, ?string $reason, ?bool $partnerAgreed = null): QuotationVersion
    {
        $b = QuotationCalculator::calculate($content);
        $number = $q->current_version + 1;

        $v = new QuotationVersion;
        $v->forceFill([
            'quotation_id' => $q->id,
            'version' => $number,
            'kind' => $kind,
            'content' => $content,
            'total' => $b['baseTotal'],
            'items_base' => $b['itemsBase'],
            'discount_total' => $b['discountTotal'],
            'tax_total' => $b['taxTotal'],
            'advance' => $b['advance'],
            'reason' => $reason,
            'author_type' => $author->isPartnerUser() ? 'partner' : 'staff',
            'author_id' => $author->id,
            'author_name' => mb_substr($author->name, 0, 160),
            'partner_agreed' => $kind === QuotationVersionKind::Negotiated ? (bool) $partnerAgreed : null,
        ])->save();

        $q->current_version = $number;
        $q->unsetRelation('versions');

        return $v;
    }
}
