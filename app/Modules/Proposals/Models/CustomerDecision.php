<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Models;

use App\Modules\Proposals\Domain\DecisionChannel;
use App\Modules\Proposals\Domain\DecisionKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A customer decision on a published proposal version (append-only; M2 spec
 * § 1.3). Morph alias `customer_decision`. One `accepted` decision per
 * proposal version (partial unique index).
 *
 * @property string $id
 * @property string $proposal_id
 * @property int $proposal_version
 * @property string $event_id
 * @property string|null $package_id
 * @property DecisionKind $kind
 * @property list<string> $accepted_line_ids
 * @property list<string> $selected_optional_ids
 * @property string|null $message ≤ 2000
 * @property DecisionChannel $channel
 * @property string|null $channel_detail phone, whatsapp, email, in_person, customer_app
 * @property string $actor_type `customer` | `staff`
 * @property string $actor_id customer account id / user id
 * @property string $actor_name customer name, or "{customer} via {staff}"
 * @property string|null $recorded_by_id
 * @property int|null $total breakdown total for accept kinds (internal)
 * @property string|null $idempotency_key
 * @property Carbon $created_at
 * @property-read Proposal $proposal
 */
class CustomerDecision extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'customer_decisions';

    protected $guarded = ['id'];

    protected $attributes = [
        'accepted_line_ids' => '[]',
        'selected_optional_ids' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'proposal_version' => 'integer',
            'kind' => DecisionKind::class,
            'accepted_line_ids' => 'array',
            'selected_optional_ids' => 'array',
            'channel' => DecisionChannel::class,
            'total' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('customer_decisions is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('customer_decisions is append-only.');
        });
    }

    /** @return BelongsTo<Proposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
