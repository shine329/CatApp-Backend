<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\VenueKind;
use App\Modules\Events\Support\JsonObject;
use App\Modules\Identity\Models\User;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An event request (M1 spec § 6.1). Morph alias `event`.
 *
 * `status_internal` / `status_customer` are derived and written only by
 * `EventStatusRefresher`; activity writes touch `last_activity_at` without
 * bumping `version` (spec § 6.1).
 *
 * @property string $id
 * @property string|null $reference
 * @property string $customer_id
 * @property string $name
 * @property string|null $category_id
 * @property string|null $custom_category_name
 * @property Carbon|null $date
 * @property bool $date_flexible
 * @property bool $date_undecided
 * @property list<string> $alternative_dates
 * @property string|null $start_time
 * @property string|null $end_time
 * @property int|null $guest_count
 * @property string $location
 * @property bool $location_undecided
 * @property float|null $location_lat
 * @property float|null $location_lng
 * @property string|null $location_place_id
 * @property VenueKind $venue_kind
 * @property string|null $venue_name
 * @property string $venue_address
 * @property EventSetting $setting
 * @property string $description
 * @property BudgetMode $budget_mode
 * @property int|null $budget_amount
 * @property int|null $budget_min
 * @property int|null $budget_max
 * @property bool $budget_flexible
 * @property list<string> $preferences
 * @property array<string, mixed> $category_answers
 * @property int|null $category_schema_version
 * @property string $other_services_note
 * @property bool $needs_service_help
 * @property int $wizard_step
 * @property LeadSource $lead_source
 * @property string|null $created_by_staff_id
 * @property string|null $assigned_executive_id
 * @property Priority $priority
 * @property Carbon|null $requirements_verified_at
 * @property bool $clarification_open
 * @property bool $is_draft
 * @property Carbon|null $submitted_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $closed_at
 * @property string|null $cancellation_reason
 * @property string|null $cancelled_by
 * @property string|null $customer_visible_notes
 * @property EventStatus $status_internal
 * @property string $status_customer
 * @property Carbon $last_activity_at
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Customer $customer
 * @property-read EventCategory|null $category
 * @property-read User|null $executive
 * @property-read User|null $createdByStaff
 * @property-read Collection<int, ServiceRequest> $serviceRequests
 */
class Event extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Event not found.';

    protected $table = 'events';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'name' => '',
        'alternative_dates' => '[]',
        'preferences' => '[]',
        'category_answers' => '{}',
        'location' => '',
        'venue_address' => '',
        'description' => '',
        'other_services_note' => '',
        'venue_kind' => 'undecided',
        'setting' => 'undecided',
        'budget_mode' => 'undecided',
        'budget_flexible' => true,
        'priority' => 'normal',
        'date_flexible' => false,
        'date_undecided' => false,
        'location_undecided' => false,
        'needs_service_help' => false,
        'wizard_step' => 0,
        'clarification_open' => false,
        'is_draft' => true,
        'status_internal' => 'draft',
        'status_customer' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'date_flexible' => 'boolean',
            'date_undecided' => 'boolean',
            'alternative_dates' => 'array',
            'guest_count' => 'integer',
            'location_undecided' => 'boolean',
            'location_lat' => 'float',
            'location_lng' => 'float',
            'venue_kind' => VenueKind::class,
            'setting' => EventSetting::class,
            'budget_mode' => BudgetMode::class,
            'budget_amount' => 'integer',
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'budget_flexible' => 'boolean',
            'preferences' => 'array',
            'category_answers' => JsonObject::class,
            'category_schema_version' => 'integer',
            'needs_service_help' => 'boolean',
            'wizard_step' => 'integer',
            'lead_source' => LeadSource::class,
            'priority' => Priority::class,
            'requirements_verified_at' => 'datetime',
            'clarification_open' => 'boolean',
            'is_draft' => 'boolean',
            'submitted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'closed_at' => 'datetime',
            'status_internal' => EventStatus::class,
            'last_activity_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<EventCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(EventCategory::class, 'category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function executive(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_executive_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdByStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_staff_id');
    }

    /** @return HasMany<ServiceRequest, $this> */
    public function serviceRequests(): HasMany
    {
        return $this->hasMany(ServiceRequest::class)->orderBy('sort_order')->orderBy('created_at')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->cancelled_at === null && $this->closed_at === null;
    }

    /** Created in the mobile app and not yet submitted: invisible to staff (decision 1). */
    public function isCustomerDraft(): bool
    {
        return $this->is_draft && $this->created_by_staff_id === null;
    }

    /** `yyyy-MM-dd` or null. */
    public function dateString(): ?string
    {
        return $this->date?->toDateString();
    }

    /** Label for audit entries and task descriptions. */
    public function label(): string
    {
        return $this->reference ?? 'Draft '.$this->id;
    }
}
