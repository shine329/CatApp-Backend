<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Models;

use App\Modules\Bookings\Domain\RevisionKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry of a booking's history (M3 spec § 2.2; console
 * `BookingRevision`). Append-only: write with `BookingEffects::revision`.
 *
 * @property string $id
 * @property string $booking_id
 * @property RevisionKind $kind
 * @property string $summary e.g. `confirmed → preparation`
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property string $by_kind `staff` | `partner` | `customer` | `system`
 * @property string|null $by_id user id (staff/partner) or customer id
 * @property string $by_name
 * @property string|null $reason
 * @property Carbon $created_at
 * @property-read Booking $booking
 */
class BookingRevision extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'booking_revisions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kind' => RevisionKind::class,
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('booking_revisions is append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('booking_revisions is append-only.');
        });
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
