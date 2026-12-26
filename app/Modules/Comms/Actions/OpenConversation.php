<?php

declare(strict_types=1);

namespace App\Modules\Comms\Actions;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Support\ConversationAccess;
use App\Modules\Comms\Support\Threads;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/conversations`: opens (or reuses) the conversation with a
 * customer or a partner, about an event or in general. The customer, partner
 * and event must be ones the caller can see.
 */
final class OpenConversation
{
    public function __construct(
        private readonly CustomerVisibility $customers,
        private readonly EventVisibility $events,
    ) {}

    /** @param array<string, mixed> $input */
    public function __invoke(array $input, User $actor): Conversation
    {
        $eventId = self::id($input, 'eventId');
        $event = $eventId !== null ? $this->events->findOrFail($eventId, $actor) : null;

        switch ($input['channel'] ?? null) {
            case Conversation::CUSTOMER:
                $customer = $this->customers->findOrFail(self::id($input, 'customerId') ?? '', $actor);
                if ($event !== null && $event->customer_id !== $customer->id) {
                    throw Errors::invalid(['eventId' => ['This event belongs to another customer.']], 'This event belongs to another customer.');
                }
                if ($customer->isMerged()) {
                    throw Errors::conflict('This customer was merged into another record. Open that one instead.');
                }
                if ($event !== null && $event->is_draft) {
                    throw Errors::conflict('Submit this event before messaging the customer about it.');
                }
                $c = $event !== null ? Threads::forEvent($event) : Threads::general($customer);
                break;
            case Conversation::PARTNER:
                $partner = $actor->hasAnyPermission('partners.view') ? ServicePartner::query()->find(self::id($input, 'partnerId') ?? '') : null;
                if ($partner === null) {
                    throw new HttpException(404, 'Partner not found.');
                }
                $srId = self::id($input, 'serviceRequestId');
                $sr = $srId !== null && $event !== null ? ServiceRequest::query()->whereKey($srId)->where('event_id', $event->id)->first() : null;
                if ($srId !== null && $sr === null) {
                    throw new HttpException(404, ServiceRequest::NOT_FOUND);
                }
                $c = Threads::forPartner($partner, $event, $sr);
                break;
            default:
                throw Errors::invalid(['channel' => ['Choose customer or partner.']]);
        }

        if (! ConversationAccess::staffScope(Conversation::query(), $actor)->whereKey($c->id)->exists() && $c->handler() !== null) {
            throw Errors::conflict("{$c->handler()->name} is handling this conversation.");
        }
        $c->opened_by_id ??= $actor->id;
        if ($c->handler() === null && $c->last_message_at === null) {
            $c->assignee_id = $actor->id;
        }
        if ($c->isDirty()) {
            $c->save();
        }

        return $c;
    }

    /** @param array<string, mixed> $input */
    private static function id(array $input, string $key): ?string
    {
        $v = $input[$key] ?? null;

        return is_string($v) && $v !== '' && strlen($v) <= 26 ? $v : null;
    }
}
