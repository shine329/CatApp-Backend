<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Models;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A booking (M3 spec § 2.1), created from one accepted proposal line.
 * Morph alias `booking`. Money in paise: `margin` = `agreed_amount` −
 * `partner_payable` (kept by every writer; DB check). Status changes go
 * through `BookingTransitions::set` (state machine, revision, audit).
 *
 * @property string $id
 * @property string $reference `BKG-YYYY-NNNN`
 * @property string $event_id
 * @property string $customer_id
 * @property string $service_request_id
 * @property string $service_category_id
 * @property string $partner_id
 * @property string $accepted_line_id
 * @property string $source `proposal` | `quotation` (M3b: accepted directly in the app)
 * @property string|null $proposal_id null for quotation-source bookings
 * @property int|null $proposal_version
 * @property string|null $proposal_line_id
 * @property string $quotation_id
 * @property int $quotation_version
 * @property string|null $decision_id null for quotation-source bookings
 * @property string $package_name quotation version `packageName`
 * @property list<string> $scope inclusions + "Optional: {title}" per extra
 * @property list<string> $selected_optional_ids `"{lineId}:{extraId}"`
 * @property Carbon|null $service_date
 * @property string|null $start_time `HH:mm`
 * @property string $location
 * @property int $agreed_amount customer price, tax inclusive
 * @property int $partner_payable INTERNAL
 * @property int $margin INTERNAL, agreed − partner payable
 * @property BookingStatus $status
 * @property BookingStatus|null $status_before_cancellation restored when a cancellation is declined
 * @property bool $partner_reconfirmed the partner confirmed availability (reset by reschedule / replacement)
 * @property Carbon|null $partner_confirmed_at
 * @property Carbon|null $confirmed_at
 * @property string|null $confirmed_by_id
 * @property Carbon|null $completed_at
 * @property Carbon|null $completed_by_partner_at the partner reported the service delivered
 * @property string|null $completion_note
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason `"{by}: {reason}"`
 * @property string|null $dispute_reason
 * @property string|null $assigned_executive_id
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read Customer $customer
 * @property-read ServiceRequest $serviceRequest
 * @property-read ServicePartner $partner
 * @property-read AcceptedLine $acceptedLine
 * @property-read User|null $executive
 * @property-read Collection<int, BookingRevision> $revisions
 * @property-read Collection<int, BookingChangeRequest> $changeRequests
 * @property-read Review|null $review
 */
class Booking extends Model
{
    use HasUlids;
    use HasVersion;

    public const NOT_FOUND = 'Booking not found.';

    protected $table = 'bookings';

    protected $guarded = ['id', 'version'];

    protected $attributes = [
        'status' => 'confirmation_pending',
        'source' => 'proposal',
        'scope' => '[]',
        'selected_optional_ids' => '[]',
        'location' => '',
        'partner_reconfirmed' => false,
    ];

    protected function casts(): array
    {
        return [
            'proposal_version' => 'integer',
            'quotation_version' => 'integer',
            'scope' => 'array',
            'selected_optional_ids' => 'array',
            'service_date' => 'date',
            'agreed_amount' => 'integer',
            'partner_payable' => 'integer',
            'margin' => 'integer',
            'status' => BookingStatus::class,
            'status_before_cancellation' => BookingStatus::class,
            'partner_reconfirmed' => 'boolean',
            'partner_confirmed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'completed_by_partner_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class);
    }

    /** @return BelongsTo<AcceptedLine, $this> */
    public function acceptedLine(): BelongsTo
    {
        return $this->belongsTo(AcceptedLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function executive(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_executive_id');
    }

    /** @return HasMany<BookingRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(BookingRevision::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<BookingChangeRequest, $this> */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(BookingChangeRequest::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasOne<Review, $this> */
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    public function dateString(): ?string
    {
        return $this->service_date?->toDateString();
    }

    /** Sets both amounts and recomputes the margin (the DB check requires it). */
    public function setAmounts(int $agreedAmount, int $partnerPayable): void
    {
        $this->agreed_amount = $agreedAmount;
        $this->partner_payable = $partnerPayable;
        $this->margin = $agreedAmount - $partnerPayable;
    }
}
