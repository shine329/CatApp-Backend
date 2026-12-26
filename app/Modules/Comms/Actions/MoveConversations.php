<?php

declare(strict_types=1);

namespace App\Modules\Comms\Actions;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Models\Message;
use App\Modules\Comms\Support\Threads;
use App\Modules\Customers\Models\Customer;

/**
 * Customer merge: the source's conversations move to the target. Both may
 * have a general one (one per customer); then the messages are joined in time
 * order into the target's. Runs in the merge transaction.
 */
final class MoveConversations
{
    public static function between(Customer $source, Customer $target): int
    {
        $moved = Conversation::query()->where('customer_id', $source->id)->whereNotNull('event_id')->update(['customer_id' => $target->id]);

        $general = Conversation::query()->where('thread_key', Threads::generalKey($source->id))->lockForUpdate()->first();
        if ($general === null) {
            return $moved;
        }
        $into = Conversation::query()->where('thread_key', Threads::generalKey($target->id))->lockForUpdate()->first();
        if ($into === null) {
            $general->update(['customer_id' => $target->id, 'thread_key' => Threads::generalKey($target->id)]);

            return $moved + 1;
        }

        $messages = Message::query()->whereIn('conversation_id', [$general->id, $into->id])->orderBy('sent_at')->orderBy('id')->get();
        $read = ['staff' => 0, 'customer' => 0];
        $unread = ['staff' => false, 'customer' => false];
        // Two passes: numbers are unique per conversation, so move out of the way first.
        $offset = $general->last_seq + $into->last_seq + 1;
        foreach ($messages as $i => $m) {
            $from = $m->conversation_id === $general->id ? $general : $into;
            foreach (['staff' => $from->staff_read_seq, 'customer' => $from->customer_read_seq] as $side => $seq) {
                // Read up to the first message this side has not read.
                $unread[$side] = $unread[$side] || $m->seq > $seq;
                if (! $unread[$side]) {
                    $read[$side] = $i + 1;
                }
            }
            $m->client_id = $m->conversation_id === $general->id ? null : $m->client_id;
            $m->conversation_id = $into->id;
            $m->seq = $offset + $i;
            $m->save();
        }
        foreach ($messages as $i => $m) {
            $m->update(['seq' => $i + 1]);
        }

        $newer = ($general->last_message_at?->getTimestamp() ?? 0) > ($into->last_message_at?->getTimestamp() ?? 0) ? $general : $into;
        $into->forceFill([
            'last_seq' => $messages->count(),
            'staff_read_seq' => $read['staff'],
            'customer_read_seq' => $read['customer'],
            'last_message_at' => $newer->last_message_at,
            'last_message_preview' => $newer->last_message_preview,
            'status' => $newer->status,
            'assignee_id' => $into->assignee_id ?? $general->assignee_id,
            'opened_by_id' => $into->opened_by_id ?? $general->opened_by_id,
        ])->save();
        $general->delete();

        return $moved + 1;
    }
}
