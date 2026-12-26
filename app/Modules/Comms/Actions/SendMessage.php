<?php

declare(strict_types=1);

namespace App\Modules\Comms\Actions;

use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Models\Message;
use App\Modules\Comms\Support\Sender;
use App\Modules\Events\Actions\Support\CustomerTouch;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\Outbox;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Adds a message to a conversation the caller may already open.
 *
 *   - `text` (trimmed, ≤ 4000) or a file is required;
 *   - `clientId` is stored once per sender side: a retry returns the first
 *     message instead of adding another;
 *   - files must be the sender's own message uploads, ≤ 10, and readable by
 *     the other side when the message is;
 *   - customers and partners send plain in-app messages only. Staff may also
 *     add an internal note, log a call, or record a WhatsApp message or email
 *     they sent elsewhere; those stay staff only.
 *
 * A message from outside reopens the conversation, one from staff marks it
 * waiting. The other side gets a notification intent (outbox; nothing is
 * pushed yet). Message text is never written to the audit log.
 */
final class SendMessage
{
    public const EMPTY = 'Type a message or attach a file.';

    public const TOO_LONG = 'Messages can be up to 4000 characters.';

    /** @param array<string, mixed> $input */
    public function __invoke(Conversation $conversation, Sender $sender, array $input): Message
    {
        $text = is_string($input['text'] ?? null) ? trim(str_replace("\0", '', $input['text'])) : '';
        if (mb_strlen($text) > Message::MAX_LENGTH) {
            throw Errors::app(['text' => self::TOO_LONG]);
        }
        [$kind, $channel] = self::kindAndChannel($sender, $input);
        $topic = $input['topic'] ?? null;
        $topic = $sender->isStaff() || ! in_array($topic, Message::TOPICS, true) ? 'text' : (string) $topic;
        $clientId = $input['clientId'] ?? null;
        if ($clientId !== null && (! is_string($clientId) || $clientId === '' || strlen($clientId) > 64)) {
            throw Errors::app(['clientId' => 'Use at most 64 characters.']);
        }
        $outside = $kind === 'message' && $channel === 'in_app';

        return DB::transaction(function () use ($conversation, $sender, $input, $text, $kind, $channel, $topic, $clientId, $outside): Message {
            $c = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($clientId !== null) {
                $sent = $c->messages()->where('sender_kind', $sender->kind)->where('client_id', $clientId)->first();
                if ($sent !== null) {
                    return $sent;
                }
            }
            $files = self::files($c, $sender, $input['attachmentIds'] ?? [], $outside);
            if ($text === '' && $files === []) {
                throw Errors::app(['text' => self::EMPTY]);
            }

            $now = Carbon::now();
            $c->last_seq++;
            $m = new Message;
            $m->forceFill([
                'conversation_id' => $c->id,
                'seq' => $c->last_seq,
                'kind' => $kind,
                'topic' => $topic,
                'sender_kind' => $sender->kind,
                'sender_id' => $sender->id,
                'sender_name' => mb_substr($sender->name, 0, 160),
                'text' => $text,
                'channel' => $channel,
                'client_id' => $clientId,
                'sent_at' => $now,
            ])->save();
            foreach ($files as $i => $file) {
                $m->attachments()->attach($file->id, ['position' => $i]);
            }

            if ($outside) {
                $c->last_message_at = $now;
                $c->last_message_preview = $text !== '' ? mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, 120) : (count($files) === 1 ? '1 file' : count($files).' files');
                $c->status = $sender->isStaff() ? 'waiting' : 'open';
            }
            // Whoever answers a conversation nobody looks after picks it up.
            if ($sender->isStaff() && $outside && $c->handler() === null) {
                $c->assignee_id = $sender->id;
            }
            $c->save();

            if ($outside) {
                self::notify($c, $m, $sender);
            }
            if ($c->customer_id !== null && $kind !== 'internal_note') {
                CustomerTouch::interacted($c->customer_id, submitted: false);
            }

            return $m;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: string}
     */
    private static function kindAndChannel(Sender $sender, array $input): array
    {
        if (! $sender->isStaff()) {
            return ['message', 'in_app'];
        }
        $kind = $input['kind'] ?? 'message';
        if (! is_string($kind) || ! in_array($kind, Message::STAFF_KINDS, true)) {
            throw Errors::app(['kind' => 'Choose a message, an internal note or a call log.']);
        }
        if ($kind === 'call_log') {
            return [$kind, 'phone'];
        }
        if ($kind === 'internal_note') {
            return [$kind, 'in_app'];
        }
        $channel = $input['channel'] ?? 'in_app';
        if (! is_string($channel) || ! in_array($channel, ['in_app', 'whatsapp_manual', 'email_manual'], true)) {
            throw Errors::app(['channel' => 'Choose how the message was sent.']);
        }

        return [$kind, $channel];
    }

    /** @return list<Attachment> */
    private static function files(Conversation $c, Sender $sender, mixed $ids, bool $outside): array
    {
        if ($ids === null || $ids === []) {
            return [];
        }
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > Message::MAX_ATTACHMENTS || array_filter($ids, fn ($id) => ! is_string($id)) !== []) {
            throw Errors::app(['attachmentIds' => 'You can attach up to 10 files.']);
        }
        /** @var list<string> $ids */
        $ids = array_values(array_unique($ids));
        $found = Attachment::query()->whereIn('id', $ids)
            ->where('purpose', 'message_attachment')
            ->where('owner_type', $sender->ownerType)
            ->where('owner_id', $sender->ownerId)
            ->get()->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            $a = $found->get($id) ?? throw Errors::app(['attachmentIds' => 'One of the files is not available. Attach it again.']);
            if ($outside && ! in_array($a->visibility, [$c->channel, 'shared'], true)) {
                throw Errors::app(['attachmentIds' => "“{$a->original_name}” was attached as an internal file. Attach it again to send it."]);
            }
            $out[] = $a;
        }

        return $out;
    }

    private static function notify(Conversation $c, Message $m, Sender $sender): void
    {
        $body = mb_substr($m->text !== '' ? $m->text : (string) $c->last_message_preview, 0, 160);
        $payload = ['conversationId' => $c->id, 'eventId' => $c->event_id];
        if (! $sender->isStaff()) {
            $handler = $c->handler();
            $to = $handler !== null ? [$handler->id] : PermissionHolders::activeInternalUserIds('events.assign');
            Outbox::toUsers('message', $to, "New message from {$sender->name}", $body, "/app/communications?c={$c->id}", "message:{$m->id}", null, $payload);

            return;
        }
        if ($c->customer_id !== null) {
            $link = $c->event_id !== null ? "/events/{$c->event_id}/chat" : "/support/conversations/{$c->id}";
            Outbox::toCustomer('message', $c->customer_id, 'New message from CatApp', $body, $link, "message:{$m->id}", $payload);

            return;
        }
        /** @var list<string> $users */
        $users = User::query()->where('partner_id', $c->partner_id)->where('status', UserStatus::Active->value)->pluck('id')->all();
        Outbox::toUsers('message', $users, 'New message from CatApp', $body, "/partner/messages?c={$c->id}", "message:{$m->id}", null, $payload);
    }
}
