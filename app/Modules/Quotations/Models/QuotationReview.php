<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry of a quotation's review log (append-only; console `ReviewAction`).
 *
 * @property string $id
 * @property string $quotation_id
 * @property string $action review_started, revision_requested, clarification_requested, approved, rejected, negotiation_note, price_set, override_requested, override_approved, override_rejected, withdrawn, expired, submitted, revised, superseded
 * @property string|null $note
 * @property int|null $version
 * @property list<array{itemId: string, comment: string}>|null $line_comments
 * @property string $by_type `staff` | `partner` | `system`
 * @property string|null $by_id
 * @property string $by_name
 * @property Carbon $created_at
 */
class QuotationReview extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    /** Allowed `action` values (DB check). */
    public const ACTIONS = [
        'review_started', 'revision_requested', 'clarification_requested', 'approved', 'rejected', 'negotiation_note',
        'price_set', 'override_requested', 'override_approved', 'override_rejected', 'withdrawn', 'expired',
        'submitted', 'revised', 'superseded',
    ];

    protected $table = 'quotation_reviews';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'line_comments' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('quotation_reviews is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('quotation_reviews is append-only.');
        });
    }
}
