<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Models;

use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Domain\ChangeRequestType;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer's request to change or cancel a booking (M3 spec § 2.3, § 5).
 * Morph alias `booking_change_request`. Staff move it to `in_review` and
 * decide it with a `response` the customer sees. One open request per
 * booking (partial unique).
 *
 * @property string $id
 * @property string $booking_id
 * @property string $customer_id
 * @property ChangeRequestType $type
 * @property string $message 5–1000 characters
 * @property ChangeRequestStatus $status
 * @property string|null $response staff reply shown to the customer
 * @property string|null $decided_by_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read Customer $customer
 * @property-read User|null $decidedBy
 */
class BookingChangeRequest extends Model
{
    use HasUlids;

    public const NOT_FOUND = 'Change request not found.';

    protected $table = 'booking_change_requests';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => 'submitted',
    ];

    protected function casts(): array
    {
        return [
            'type' => ChangeRequestType::class,
            'status' => ChangeRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }
}
