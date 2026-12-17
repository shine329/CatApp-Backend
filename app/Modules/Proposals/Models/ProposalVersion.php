<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A published proposal version (append-only; M2 spec § 1.3). `content` is
 * the full internal `ProposalVersion`; `customer_snapshot` is the § 6
 * allow-list output written once at publish — the app reads only that.
 *
 * @property string $id
 * @property string $proposal_id
 * @property int $version
 * @property array<string, mixed> $content internal `ProposalVersion` incl. partnerPayable, publishedAt, publishedById
 * @property array<string, mixed> $customer_snapshot
 * @property list<string> $service_request_ids SRs with a line (derivation input)
 * @property Carbon $valid_until copy of `content.validUntil`
 * @property Carbon $published_at
 * @property string $published_by_id
 * @property Carbon $created_at
 * @property-read Proposal $proposal
 */
class ProposalVersion extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'proposal_versions';

    protected $guarded = ['id'];

    protected $attributes = [
        'service_request_ids' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'content' => 'array',
            'customer_snapshot' => 'array',
            'service_request_ids' => 'array',
            'valid_until' => 'date',
            'published_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('proposal_versions is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('proposal_versions is append-only.');
        });
    }

    /** @return BelongsTo<Proposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
