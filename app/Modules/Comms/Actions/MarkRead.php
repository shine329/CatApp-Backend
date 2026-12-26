<?php

declare(strict_types=1);

namespace App\Modules\Comms\Actions;

use App\Modules\Comms\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Moves one side's "read up to" forward, never back. With `messageId` (the
 * last one shown) a message that arrives meanwhile stays unread.
 */
final class MarkRead
{
    /** @param 'staff'|'customer'|'partner' $side */
    public static function handle(Conversation $c, string $side, mixed $messageId): void
    {
        $seq = $c->last_seq;
        if (is_string($messageId) && $messageId !== '') {
            $seq = $c->messages()->whereKey($messageId)->value('seq');
            if (! is_int($seq)) {
                return;
            }
        }
        $column = "{$side}_read_seq";
        DB::table('conversations')->where('id', $c->id)->where($column, '<', $seq)->update([$column => $seq]);
    }
}
