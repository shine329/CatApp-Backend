<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Comms\Models\Message;
use App\Modules\Files\Models\Attachment;

/** Files a customer or partner may open because they were sent in their own conversation. */
final class MessageAttachmentAccess
{
    public static function customer(string $customerId, Attachment $attachment): bool
    {
        return self::sentIn('customer_id', $customerId, $attachment);
    }

    public static function partner(string $partnerId, Attachment $attachment): bool
    {
        return self::sentIn('partner_id', $partnerId, $attachment);
    }

    private static function sentIn(string $column, string $id, Attachment $attachment): bool
    {
        return Message::query()->visibleOutside()
            ->whereIn('id', fn ($q) => $q->select('message_id')->from('message_attachments')->where('attachment_id', $attachment->id))
            ->whereIn('conversation_id', fn ($q) => $q->select('id')->from('conversations')->where($column, $id))
            ->exists();
    }
}
