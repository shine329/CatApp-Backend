<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Models;

use App\Modules\Quotations\Domain\QuotationVersionKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An immutable quotation version (append-only; M2 spec § 1.2). `total` is the
 * base total without optional extras (API `total`); the other money columns
 * are computed from `content` by `QuotationCalculator` at insert, for reports.
 *
 * @property string $id
 * @property string $quotation_id
 * @property int $version 1, 2, …
 * @property QuotationVersionKind $kind
 * @property array<string, mixed> $content `QuotationContent`
 * @property int $total
 * @property int $items_base
 * @property int $discount_total
 * @property int $tax_total
 * @property int $advance
 * @property string|null $reason
 * @property string $author_type `partner` | `staff`
 * @property string $author_id user id
 * @property string $author_name
 * @property bool|null $partner_agreed negotiated versions only
 * @property Carbon $created_at
 * @property-read Quotation $quotation
 */
class QuotationVersion extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'quotation_versions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'kind' => QuotationVersionKind::class,
            'content' => 'array',
            'total' => 'integer',
            'items_base' => 'integer',
            'discount_total' => 'integer',
            'tax_total' => 'integer',
            'advance' => 'integer',
            'partner_agreed' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('quotation_versions is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('quotation_versions is append-only.');
        });
    }

    /** @return BelongsTo<Quotation, $this> */
    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    /** `content.validUntil` (IsoDate) or null. */
    public function validUntil(): ?string
    {
        $v = $this->content['validUntil'] ?? null;

        return is_string($v) && $v !== '' ? $v : null;
    }
}
