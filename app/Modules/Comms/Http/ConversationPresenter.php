<?php

declare(strict_types=1);

namespace App\Modules\Comms\Http;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Models\Message;
use App\Modules\Comms\Support\Unread;
use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Files\Models\Attachment;

/** Conversations and messages as the console (`ConversationView`, `Message`) and the app (`messaging.dart`) read them. */
final class ConversationPresenter
{
    public const WITH = ['customer', 'partner', 'event.executive', 'assignee'];

    /** Newest messages returned with a thread. */
    public const LIMIT = 500;

    /**
     * @param  iterable<Conversation>  $conversations
     * @param  'staff'|'partner'  $side
     * @return list<array<string, mixed>>
     */
    public static function console(iterable $conversations, string $side): array
    {
        $list = array_values([...$conversations]);
        $unread = Unread::counts(array_map(fn (Conversation $c): string => $c->id, $list), $side);

        $out = [];
        foreach ($list as $c) {
            $handler = $c->handler();
            $n = $unread[$c->id] ?? 0;
            $row = [
                'id' => $c->id,
                'channel' => $c->channel,
                'title' => self::consoleTitle($c, $side),
                'partnerId' => $c->partner_id,
                'partnerName' => $c->partner?->business_name,
                'eventId' => $c->event_id,
                'eventReference' => $c->event?->reference,
                'serviceRequestId' => $c->service_request_id,
                'assigneeName' => $handler?->name,
                'status' => $c->status,
                'unreadForStaff' => $side === 'staff' ? $n : 0,
                'unreadForPartner' => $side === 'partner' ? $n : 0,
                'lastMessageAt' => ($c->last_message_at ?? $c->created_at)->toIso8601ZuluString(),
                'lastMessagePreview' => $c->last_message_preview ?? 'Conversation started',
            ];
            if ($side === 'staff') {
                $row += ['customerId' => $c->customer_id, 'customerName' => self::customerName($c), 'assigneeId' => $handler?->id];
            }
            $out[] = array_filter($row, fn (mixed $v): bool => $v !== null);
        }

        return $out;
    }

    /**
     * @param  'staff'|'partner'  $side
     * @return array<string, mixed> `ConversationThread`
     */
    public static function thread(Conversation $c, string $side): array
    {
        $c->loadMissing(self::WITH);
        $staff = $side === 'staff';
        $messages = self::latest($c, $staff);
        // What staff want to know: has the customer or partner seen it?
        $seen = $c->channel === Conversation::PARTNER ? $c->partner_read_seq : $c->customer_read_seq;

        return [
            'conversation' => self::console([$c], $side)[0],
            'messages' => array_map(function (Message $m) use ($staff, $seen): array {
                $row = [
                    'id' => $m->id,
                    'conversationId' => $m->conversation_id,
                    'kind' => $m->kind,
                    'topic' => $m->topic,
                    'senderKind' => $m->sender_kind,
                    'senderName' => $m->sender_name,
                    'text' => $m->text,
                    'attachments' => self::files($m, $staff ? 'admin' : 'partner'),
                    'sentAt' => $m->sent_at->toIso8601ZuluString(),
                    'channel' => $m->channel,
                    'clientId' => $m->client_id,
                ];
                if ($staff) {
                    $row['senderId'] = $m->sender_id;
                    $row['read'] = $m->sender_kind === 'staff' && $m->isVisibleOutside() && $m->seq <= $seen;
                }

                return array_filter($row, fn (mixed $v): bool => $v !== null);
            }, $messages),
            'canSeeInternal' => $staff,
        ];
    }

    /**
     * @param  iterable<Conversation>  $conversations
     * @return list<array<string, mixed>> the app's `Conversation`
     */
    public static function app(iterable $conversations): array
    {
        $list = array_values([...$conversations]);
        $unread = Unread::counts(array_map(fn (Conversation $c): string => $c->id, $list), 'customer');

        return array_map(function (Conversation $c) use ($unread): array {
            $agent = $c->handler();

            return [
                'id' => $c->id,
                'type' => $c->event_id !== null ? 'event' : 'support',
                'title' => $c->event !== null ? $c->event->name : 'CatApp support',
                'eventId' => $c->event_id,
                'agent' => $agent === null ? null : [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'designation' => $agent->title !== null && $agent->title !== '' ? $agent->title : 'Customer care executive',
                    'availability' => 'Replies here in the app',
                ],
                'unreadCount' => $unread[$c->id] ?? 0,
                'lastMessagePreview' => $c->last_message_preview,
                'updatedAt' => ($c->last_message_at ?? $c->created_at)->toIso8601ZuluString(),
            ];
        }, $list);
    }

    /** @return list<array<string, mixed>> */
    public static function appMessages(Conversation $c): array
    {
        return array_map(fn (Message $m): array => self::appMessage($c, $m), self::latest($c, false));
    }

    /** @return array<string, mixed> the app's `Message` */
    public static function appMessage(Conversation $c, Message $m): array
    {
        return [
            'id' => $m->id,
            'clientId' => $m->sender_kind === 'customer' ? $m->client_id : null,
            'conversationId' => $m->conversation_id,
            'sender' => match ($m->sender_kind) {
                'customer' => 'customer',
                'staff' => 'agent',
                default => 'system',
            },
            'senderName' => $m->sender_name,
            'text' => $m->text,
            'attachments' => self::files($m, 'app'),
            'sentAt' => $m->sent_at->toIso8601ZuluString(),
            'deliveryState' => $m->sender_kind === 'customer' && $m->seq <= $c->staff_read_seq ? 'read' : 'sent',
            'kind' => $m->topic,
        ];
    }

    /** @return list<Message> oldest first */
    private static function latest(Conversation $c, bool $internal): array
    {
        return array_values($c->messages()->with('attachments')
            ->when(! $internal, fn ($q) => $q->visibleOutside())
            ->orderByDesc('seq')->limit(self::LIMIT)->get()->reverse()->all());
    }

    /** @return list<array<string, mixed>> */
    private static function files(Message $m, string $surface): array
    {
        return array_values($m->attachments->map(fn (Attachment $a): array => (new AttachmentResource($a, $surface))->resolve())->all());
    }

    /** A customer who has not saved a name yet reads as "Customer". */
    private static function customerName(Conversation $c): ?string
    {
        return $c->customer === null ? null : (trim($c->customer->name) !== '' ? $c->customer->name : 'Customer');
    }

    private static function consoleTitle(Conversation $c, string $side): string
    {
        $name = $side === 'partner' ? 'CatApp team' : (self::customerName($c) ?? $c->partner->business_name ?? 'Conversation');

        return $c->event !== null ? "{$name} · {$c->event->reference}" : ($side === 'staff' ? "{$name} · General" : $name);
    }
}
