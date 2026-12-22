<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A partner quotation (M2 spec § 1.2). Morph alias `quotation`. `draft` is
 * the partner's working copy (never shown to staff, decision 11); submitted
 * content lives in immutable `quotation_versions`.
 *
 * @property string $id
 * @property string $reference `QUO-YYYY-NNNN`
 * @property string $event_id
 * @property string $service_request_id
 * @property string $quotation_request_id API `invitationId`
 * @property string $partner_id
 * @property string $service_category_id
 * @property QuotationStatus $status
 * @property array<string, mixed>|null $draft `QuotationContent` working copy
 * @property int $current_version = number of versions
 * @property int|null $approved_version
 * @property string $negotiation_notes internal only
 * @property string|null $alternative_of root quotation of a group of alternatives
 * @property array<string, mixed>|null $revision_request `{message, at, byName, lineComments?}`
 * @property Carbon|null $submitted_at
 * @property Carbon|null $customer_hidden_at staff hid it from the customer (M3b § A1)
 * @property string|null $customer_hidden_by_id
 * @property string|null $customer_hidden_reason internal only
 * @property Carbon|null $customer_first_shown_at first time it became customer-visible
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read ServiceRequest $serviceRequest
 * @property-read QuotationRequest $invitation
 * @property-read ServicePartner $partner
 * @property-read Collection<int, QuotationVersion> $versions
 * @property-read Collection<int, QuotationReview> $reviews
 * @property-read Collection<int, PricingDecision> $pricingDecisions
 */
class Quotation extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Quotation not found.';

    protected $table = 'quotations';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'status' => 'draft',
        'current_version' => 0,
        'negotiation_notes' => '',
    ];

    protected function casts(): array
    {
        return [
            'status' => QuotationStatus::class,
            'draft' => 'array',
            'current_version' => 'integer',
            'approved_version' => 'integer',
            'revision_request' => 'array',
            'submitted_at' => 'datetime',
            'customer_hidden_at' => 'datetime',
            'customer_first_shown_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /** @return BelongsTo<QuotationRequest, $this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(QuotationRequest::class, 'quotation_request_id');
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class, 'partner_id');
    }

    /** @return HasMany<QuotationVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(QuotationVersion::class)->orderBy('version');
    }

    /** @return HasMany<QuotationReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(QuotationReview::class)->orderBy('created_at');
    }

    /** @return HasMany<PricingDecision, $this> */
    public function pricingDecisions(): HasMany
    {
        return $this->hasMany(PricingDecision::class)->orderBy('created_at');
    }

    /** The version row with this number (one query), or null. */
    public function versionRow(int $version): ?QuotationVersion
    {
        return QuotationVersion::query()->where('quotation_id', $this->id)->where('version', $version)->first();
    }

    /** The latest version row (one query), or null while only a draft exists. */
    public function latestVersion(): ?QuotationVersion
    {
        return $this->current_version > 0 ? $this->versionRow($this->current_version) : null;
    }
}
