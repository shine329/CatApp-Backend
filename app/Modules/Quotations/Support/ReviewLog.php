<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Models\QuotationReview;

/** Appends to a quotation's review log (`quotation_reviews`, console `ReviewAction`). */
final class ReviewLog
{
    public const SYSTEM_ID = 'system';

    public const SYSTEM_NAME = 'CatApp system';

    /**
     * @param  User|null  $by  null = the system
     * @param  list<array{itemId: string, comment: string}>|null  $lineComments
     */
    public static function add(Quotation $q, string $action, ?User $by, ?string $note = null, ?int $version = null, ?array $lineComments = null): QuotationReview
    {
        $r = new QuotationReview;
        $r->forceFill([
            'quotation_id' => $q->id,
            'action' => $action,
            'note' => $note !== null && $note !== '' ? $note : null,
            'version' => $version,
            'line_comments' => $lineComments,
            'by_type' => $by === null ? 'system' : ($by->isPartnerUser() ? 'partner' : 'staff'),
            'by_id' => $by?->id,
            'by_name' => $by !== null ? mb_substr($by->name, 0, 160) : self::SYSTEM_NAME,
        ])->save();

        return $r;
    }
}
