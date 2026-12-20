<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A quotation request sent to one partner for one service request (console
 * "invitation", M2 spec § 1.1). Morph alias `quotation_request`. API `id` =
 * this id; quotations call it `invitationId`.
 *
 * @property string $id
 * @property string $service_request_id
 * @property string $event_id
 * @property string $partner_id
 * @property InvitationStatus $status
 * @property Carbon $sent_at
 * @property string|null $sent_by_id
 * @property string|null $invited_by_customer_id set when the customer invited the partner from the app
 * @property Carbon|null $viewed_at
 * @property Carbon|null $responded_at set once (`??=`)
 * @property Carbon|null $deadline
 * @property string|null $decline_reason
 * @property string|null $clarification_question
 * @property string|null $clarification_answer
 * @property int $requirement_version_seen latest requirement revision at send (1 if none)
 * @property string $matched_by `auto_eligibility` | `manual`
 * @property list<string> $manual_reasons eligibility reasons when `manual`
 * @property string|null $withdrawn_reason
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ServiceRequest $serviceRequest
 * @property-read Event $event
 * @property-read ServicePartner $partner
 * @property-read User|null $sentBy
 * @property-read Collection<int, QuotationRequestFollowUp> $followUps
 */
class QuotationRequest extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Quotation request not found.';

    public const MATCHED_AUTO = 'auto_eligibility';

    public const MATCHED_MANUAL = 'manual';

    protected $table = 'quotation_requests';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'status' => 'sent',
        'requirement_version_seen' => 1,
        'manual_reasons' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvitationStatus::class,
            'sent_at' => 'datetime',
            'viewed_at' => 'datetime',
            'responded_at' => 'datetime',
            'deadline' => 'datetime',
            'requirement_version_seen' => 'integer',
            'manual_reasons' => 'array',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class, 'partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_id');
    }

    /** @return HasMany<QuotationRequestFollowUp, $this> */
    public function followUps(): HasMany
    {
        return $this->hasMany(QuotationRequestFollowUp::class)->orderBy('created_at');
    }

    public function isOpen(): bool
    {
        return in_array($this->status->value, InvitationStatus::openValues(), true);
    }
}
