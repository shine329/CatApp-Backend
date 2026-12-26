<?php

declare(strict_types=1);

namespace App\Modules\Comms\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A thread between CatApp staff and one customer or one partner, never both.
 *
 * @property string $id
 * @property string $channel customer | partner
 * @property string $thread_key
 * @property string|null $customer_id
 * @property string|null $partner_id
 * @property string|null $event_id
 * @property string|null $service_request_id
 * @property string|null $assignee_id null = the event's executive
 * @property string|null $opened_by_id staff user who started it
 * @property string $status open | waiting | closed
 * @property int $last_seq
 * @property int $staff_read_seq
 * @property int $customer_read_seq
 * @property int $partner_read_seq
 * @property Carbon|null $last_message_at
 * @property string|null $last_message_preview
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Customer|null $customer
 * @property-read ServicePartner|null $partner
 * @property-read Event|null $event
 * @property-read User|null $assignee
 */
class Conversation extends Model
{
    use HasUlids;

    public const CUSTOMER = 'customer';

    public const PARTNER = 'partner';

    public const STATUSES = ['open', 'waiting', 'closed'];

    public const NOT_FOUND = 'Conversation not found.';

    protected $table = 'conversations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'last_seq' => 'integer',
            'staff_read_seq' => 'integer',
            'customer_read_seq' => 'integer',
            'partner_read_seq' => 'integer',
            'last_message_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<ServicePartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ServicePartner::class, 'partner_id');
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** Who looks after it: the person assigned here, else the event's executive. */
    public function handler(): ?User
    {
        return $this->assignee ?? $this->event?->executive;
    }
}
