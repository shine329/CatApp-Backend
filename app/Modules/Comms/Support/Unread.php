<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Unread counts: messages from the other side after the last one this side has read. */
final class Unread
{
    /**
     * @param  list<string>  $conversationIds
     * @param  'staff'|'customer'|'partner'  $side
     * @return array<string, int> conversation id => unread messages (missing = 0)
     */
    public static function counts(array $conversationIds, string $side): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $out = [];
        foreach (self::query($side)->whereIn('c.id', $conversationIds)->groupBy('c.id')->selectRaw('c.id, count(*) as n')->get() as $r) {
            $out[(string) $r->id] = (int) $r->n;
        }

        return $out;
    }

    public static function forEvent(string $eventId): int
    {
        return self::query('customer')->where('c.thread_key', Threads::eventKey($eventId))->count();
    }

    public static function forPartner(string $partnerId): int
    {
        return self::query('partner')->where('c.partner_id', $partnerId)->count();
    }

    /** Unread messages waiting for this staff user: conversations they can see and that are theirs or nobody's. */
    public static function forStaff(User $user): int
    {
        $visible = ConversationAccess::staffScope(Conversation::query(), $user)
            ->leftJoin('events', 'events.id', '=', 'conversations.event_id')
            ->where(fn ($q) => $q->whereRaw('coalesce(conversations.assignee_id, events.assigned_executive_id) = ?', [$user->id])
                ->orWhereRaw('coalesce(conversations.assignee_id, events.assigned_executive_id) is null'))
            ->select('conversations.id');

        return self::query('staff')->whereIn('c.id', $visible->toBase())->count();
    }

    /** @param 'staff'|'customer'|'partner' $side */
    public static function query(string $side): Builder
    {
        $q = DB::table('messages as m')->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->whereColumn('m.seq', '>', "c.{$side}_read_seq")
            ->whereIn('m.kind', ['message', 'system'])
            ->where('m.channel', 'in_app');

        return $side === 'staff' ? $q->whereIn('m.sender_kind', ['customer', 'partner']) : $q->whereIn('m.sender_kind', ['staff', 'system']);
    }
}
