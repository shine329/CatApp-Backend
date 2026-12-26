<?php

declare(strict_types=1);

namespace App\Modules\Comms\Models;

use App\Modules\Files\Models\Attachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $conversation_id
 * @property int $seq
 * @property string $kind message | internal_note | call_log | system
 * @property string $topic the app's message kind; `text` for a plain message
 * @property string $sender_kind staff | customer | partner | system
 * @property string|null $sender_id
 * @property string $sender_name
 * @property string $text
 * @property string $channel in_app | whatsapp_manual | email_manual | phone
 * @property string|null $client_id
 * @property Carbon $sent_at
 */
class Message extends Model
{
    use HasUlids;

    public const MAX_LENGTH = 4000;

    public const MAX_ATTACHMENTS = 10;

    /** Kinds staff may send. */
    public const STAFF_KINDS = ['message', 'internal_note', 'call_log'];

    public const TOPICS = ['text', 'quotationClarification', 'quotationModification', 'bookingModification', 'complaint'];

    public $timestamps = false;

    protected $table = 'messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['seq' => 'integer', 'sent_at' => 'datetime'];
    }

    /** @return BelongsToMany<Attachment, $this> */
    public function attachments(): BelongsToMany
    {
        return $this->belongsToMany(Attachment::class, 'message_attachments')->orderByPivot('position');
    }

    /**
     * What the customer or partner may see. Internal notes, call logs and
     * records of WhatsApp messages or emails sent elsewhere are staff only.
     *
     * @param  Builder<Message>  $query
     */
    public function scopeVisibleOutside(Builder $query): void
    {
        $query->whereIn('kind', ['message', 'system'])->where('channel', 'in_app');
    }

    public function isVisibleOutside(): bool
    {
        return in_array($this->kind, ['message', 'system'], true) && $this->channel === 'in_app';
    }
}
