<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Who may open a conversation; anything else is 404.
 *
 *   staff    — needs `comms.view` (route). `events.view.all` sees every one;
 *              others see those assigned to them, those of their events, those
 *              of customers they look after, and customers' general ones that
 *              nobody has picked up yet;
 *   partner  — the partner's own channel;
 *   customer — the customer's own channel.
 */
final class ConversationAccess
{
    /**
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function staffScope(Builder $query, User $user): Builder
    {
        if ($user->hasAnyPermission('events.view.all')) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->where('conversations.assignee_id', $user->id)
            ->orWhereHas('event', fn ($e) => $e->where('assigned_executive_id', $user->id))
            ->orWhere(fn (Builder $g) => $g
                ->where('conversations.channel', Conversation::CUSTOMER)
                ->whereNull('conversations.event_id')
                ->where(fn (Builder $w) => $w
                    ->whereNull('conversations.assignee_id')
                    ->orWhereHas('customer', fn ($c) => $c->where('assigned_executive_id', $user->id)))));
    }

    /**
     * Conversations worth listing for staff: a message was sent, or staff
     * started it. (Opening an event in the app prepares an empty one.)
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public static function started(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('conversations.last_message_at')->orWhereNotNull('conversations.opened_by_id'));
    }

    public static function forStaff(string $id, User $user): Conversation
    {
        return self::find(self::staffScope(Conversation::query(), $user), $id);
    }

    public static function forPartner(string $id, string $partnerId): Conversation
    {
        return self::find(Conversation::query()->where('channel', Conversation::PARTNER)->where('partner_id', $partnerId), $id);
    }

    public static function forCustomer(string $id, Customer $customer): Conversation
    {
        return self::find(Conversation::query()->where('channel', Conversation::CUSTOMER)->where('customer_id', $customer->id), $id);
    }

    public static function notFound(): HttpException
    {
        return new HttpException(404, Conversation::NOT_FOUND);
    }

    /** @param Builder<Conversation> $query */
    private static function find(Builder $query, string $id): Conversation
    {
        $found = strlen($id) === 26 ? $query->whereKey($id)->first() : null;

        return $found ?? throw self::notFound();
    }
}
