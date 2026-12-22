<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One accepted proposal line: the M2→M3 bridge (M2 spec § 1.3). Figures are
 * fixed at acceptance (`ProposalCalculator::acceptedLines`); afterwards only
 * `booking_id` (M3) and `released_at` / `released_reason` may change, and
 * rows are never deleted. One live (unreleased) row per service request.
 *
 * M3b: `source = 'quotation'` rows come from a quotation the customer
 * accepted directly in the app; they have no proposal, decision, package or
 * proposal line, and pin `pricing_decision_id` instead.
 *
 * @property string $id
 * @property string $source `proposal` | `quotation`
 * @property string|null $decision_id null for quotation-source lines
 * @property string|null $proposal_id null for quotation-source lines
 * @property int|null $proposal_version
 * @property string|null $package_id
 * @property string|null $line_id
 * @property string|null $pricing_decision_id quotation-source lines
 * @property string $event_id
 * @property string $service_request_id
 * @property string $service_category_id
 * @property string $partner_id
 * @property string $quotation_id
 * @property int $quotation_version
 * @property string $title
 * @property int $line_payable breakdown `payable` (after discount and tax shares)
 * @property list<string> $optional_ids extras of this line
 * @property int $extras_amount Σ (price + tax) of this line's selected extras
 * @property int $agreed_amount line_payable + extras_amount
 * @property int $partner_payable line partnerPayable + extras_amount
 * @property int $commission agreed_amount − partner_payable
 * @property int $advance_amount
 * @property string|null $booking_id set in M3
 * @property Carbon|null $released_at
 * @property string|null $released_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Proposal|null $proposal
 * @property-read CustomerDecision|null $decision
 */
class AcceptedLine extends Model
{
    use HasUlids;

    /** Columns that may change after insert. */
    public const MUTABLE = ['booking_id', 'released_at', 'released_reason', 'updated_at'];

    protected $table = 'accepted_lines';

    protected $guarded = ['id'];

    public const SOURCE_PROPOSAL = 'proposal';

    public const SOURCE_QUOTATION = 'quotation';

    protected $attributes = [
        'source' => self::SOURCE_PROPOSAL,
        'optional_ids' => '[]',
        'extras_amount' => 0,
    ];

    protected function casts(): array
    {
        return [
            'proposal_version' => 'integer',
            'quotation_version' => 'integer',
            'line_payable' => 'integer',
            'optional_ids' => 'array',
            'extras_amount' => 'integer',
            'agreed_amount' => 'integer',
            'partner_payable' => 'integer',
            'commission' => 'integer',
            'advance_amount' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (AcceptedLine $line): void {
            $changed = array_diff(array_keys($line->getDirty()), self::MUTABLE);
            if ($changed !== []) {
                throw new LogicException('accepted_lines figures are immutable (tried to change '.implode(', ', $changed).').');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('accepted_lines rows are never deleted; release them instead.');
        });
    }

    /** @return BelongsTo<Proposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    /** @return BelongsTo<CustomerDecision, $this> */
    public function decision(): BelongsTo
    {
        return $this->belongsTo(CustomerDecision::class, 'decision_id');
    }

    public function isLive(): bool
    {
        return $this->released_at === null;
    }
}
