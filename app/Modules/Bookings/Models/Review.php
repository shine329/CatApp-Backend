<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Models;

use App\Modules\Bookings\Domain\ReviewSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A review of a booking (M3 spec § 2.4): one per booking, from the customer
 * (app) or recorded by staff; a customer review replaces a staff one.
 * Morph alias `review`. `verified` = linked to a completed booking. Partner
 * rating = mean of verified reviews (`PartnerRatings`). Care fields are
 * never shown to partners.
 *
 * @property string $id
 * @property string $booking_id
 * @property string $partner_id
 * @property string $event_id
 * @property string $customer_id
 * @property ReviewSource $source
 * @property int $rating 1–5
 * @property string $text ≤ 2000
 * @property int|null $quality 1–5
 * @property int|null $punctuality 1–5
 * @property int|null $communication 1–5
 * @property int|null $overall_experience 1–5
 * @property list<string> $photo_attachment_ids
 * @property int|null $care_rating 1–5, about CatApp care (never shown to partners)
 * @property string|null $care_comment never shown to partners
 * @property bool $verified
 * @property string|null $recorded_by_id staff user for `source = staff`
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read ServicePartner $partner
 * @property-read Customer $customer
 * @property-read User|null $recordedBy
 */
class Review extends Model
{
    use HasUlids;

    protected $table = 'reviews';

    protected $guarded = ['id'];

    protected $attributes = [
        'text' => '',
        'photo_attachment_ids' => '[]',
        'verified' => true,
    ];

    protected function casts(): array
    {
        return [
            'source' => ReviewSource::class,
            'rating' => 'integer',
            'quality' => 'integer',
            'punctuality' => 'integer',
            'communication' => 'integer',
            'overall_experience' => 'integer',
            'photo_attachment_ids' => 'array',
            'care_rating' => 'integer',
            'verified' => 'boolean',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }
}
