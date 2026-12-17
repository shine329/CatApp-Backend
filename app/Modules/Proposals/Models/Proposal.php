<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A proposal to the customer (M2 spec § 1.3). Morph alias `proposal`.
 * `draft` is the editable internal `ProposalVersion` (incl. partner
 * payables); published versions are immutable `proposal_versions` rows.
 *
 * @property string $id
 * @property string $reference `PRP-YYYY-NNNN`
 * @property string $event_id
 * @property ProposalStatus $status
 * @property array<string, mixed> $draft internal `ProposalVersion`
 * @property int $draft_version = `draft.version`
 * @property int|null $published_version
 * @property string $internal_notes ≤ 10,000
 * @property Carbon|null $approval_requested_at
 * @property string|null $approval_requested_by_id
 * @property Carbon|null $approval_decided_at
 * @property string|null $approval_decided_by_id never the requester (DB check); null for auto-approval
 * @property string|null $approval_decision `approved` | `rejected` | `auto_approved`
 * @property string|null $approval_note
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read Collection<int, ProposalVersion> $versions
 * @property-read Collection<int, CustomerDecision> $decisions
 */
class Proposal extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Proposal not found.';

    protected $table = 'proposals';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'status' => 'draft',
        'draft_version' => 1,
        'internal_notes' => '',
    ];

    protected function casts(): array
    {
        return [
            'status' => ProposalStatus::class,
            'draft' => 'array',
            'draft_version' => 'integer',
            'published_version' => 'integer',
            'approval_requested_at' => 'datetime',
            'approval_decided_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<ProposalVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ProposalVersion::class)->orderBy('version');
    }

    /** @return HasMany<CustomerDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(CustomerDecision::class)->orderBy('created_at');
    }

    /** The latest published version (one query), or null when never published. */
    public function publishedVersion(): ?ProposalVersion
    {
        return $this->published_version !== null
            ? ProposalVersion::query()->where('proposal_id', $this->id)->where('version', $this->published_version)->first()
            : null;
    }
}
