<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Comms\Http\ConversationPresenter;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Identity\Models\User;

/** Conversation lists shown inside other staff screens (event workspace, customer page). */
final class StaffConversations
{
    /** @return list<array<string, mixed>> */
    public static function forEvent(string $eventId, User $viewer): array
    {
        return self::where('event_id', $eventId, $viewer);
    }

    /** @return list<array<string, mixed>> */
    public static function forCustomer(string $customerId, User $viewer): array
    {
        return self::where('customer_id', $customerId, $viewer);
    }

    /** @return list<array<string, mixed>> */
    private static function where(string $column, string $id, User $viewer): array
    {
        $list = ConversationAccess::started(ConversationAccess::staffScope(Conversation::query(), $viewer))
            ->with(ConversationPresenter::WITH)->where("conversations.{$column}", $id)
            ->orderByRaw('coalesce(last_message_at, created_at) desc')->limit(100)->get();

        return ConversationPresenter::console($list, 'staff');
    }
}
