<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Support\JsonObject;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One requested service of an event (M1 spec § 6.1). Morph alias
 * `service_request`. `schema_version` is the form version the answers were
 * given against.
 *
 * @property string $id
 * @property string|null $reference
 * @property string $event_id
 * @property string $service_category_id
 * @property string $form_schema_key
 * @property int $schema_version
 * @property array<string, mixed> $answers
 * @property string $notes
 * @property bool $clarification_open
 * @property Carbon|null $quotation_deadline
 * @property string|null $preferred_partner_id
 * @property bool $alternative_partner_requested
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property ServiceRequestStatus $status_internal
 * @property string $status_customer
 * @property int $sort_order
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read ServiceCategory $category
 * @property-read Collection<int, RequirementRevision> $revisions
 */
class ServiceRequest extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Service request not found.';

    protected $table = 'service_requests';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'answers' => '{}',
        'notes' => '',
        'clarification_open' => false,
        'alternative_partner_requested' => false,
        'status_internal' => 'pendingReview',
        'status_customer' => 'pending_review',
        'sort_order' => 0,
        'schema_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'schema_version' => 'integer',
            'answers' => JsonObject::class,
            'clarification_open' => 'boolean',
            'quotation_deadline' => 'datetime',
            'alternative_partner_requested' => 'boolean',
            'cancelled_at' => 'datetime',
            'status_internal' => ServiceRequestStatus::class,
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<ServiceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }

    /** @return HasMany<RequirementRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(RequirementRevision::class)->orderBy('version');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }
}
