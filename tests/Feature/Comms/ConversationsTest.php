<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Models\Message;
use App\Modules\Comms\Support\Threads;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Models\Attachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    eventsSeed();
    Storage::fake('s3_private');
});

it('carries a chat between the customer app and the executive', function () {
    $s = commsScene();
    ['token' => $token, 'care' => $care, 'conversation' => $id, 'event' => $event] = $s;

    // Prepared but empty: the customer sees it, the staff inbox does not.
    expect(eventsApp($token, 'GET', '/conversations')->assertOk()->json('data.0'))
        ->toMatchArray(['id' => $id, 'type' => 'event', 'title' => 'Our wedding', 'eventId' => $event->id, 'unreadCount' => 0])
        ->and(eventsApp($token, 'GET', "/conversations/{$id}")->json('data.agent.name'))->toBe($care->name);
    commsStaff($care, 'GET', '/conversations')->assertOk()->assertJsonCount(0, 'data');

    commsSay($token, $id, '  Can we add a live band?  ', ['kind' => 'bookingModification'])->assertCreated()
        ->assertJsonPath('data.text', 'Can we add a live band?')
        ->assertJsonPath('data.sender', 'customer')
        ->assertJsonPath('data.kind', 'bookingModification')
        ->assertJsonPath('data.deliveryState', 'sent');

    $row = commsStaff($care, 'GET', '/conversations?unread=true&assignedToMe=true&search=live band')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row)->toMatchArray(['id' => $id, 'channel' => 'customer', 'eventReference' => $event->reference, 'assigneeId' => $care->id, 'status' => 'open', 'unreadForStaff' => 1, 'lastMessagePreview' => 'Can we add a live band?']);
    Customer::query()->update(['name' => '']);
    commsStaff($care, 'GET', '/conversations')->assertJsonPath('data.0.title', "Customer · {$event->reference}")->assertJsonPath('data.0.customerName', 'Customer');
    commsStaff($care, 'GET', '/conversations/unread-count')->assertJsonPath('data.count', 1);
    commsStaff($care, 'GET', "/events/{$event->id}")->assertJsonPath('data.conversations.0.id', $id);
    expect(DB::table('outbox_events')->where('type', 'message')->sole()->recipient_id)->toBe($care->id);

    commsStaff($care, 'POST', "/conversations/{$id}/read")->assertNoContent();
    commsStaff($care, 'GET', '/conversations/unread-count')->assertJsonPath('data.count', 0);
    expect(eventsApp($token, 'GET', "/conversations/{$id}/messages")->json('data.0.deliveryState'))->toBe('read');

    commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => 'Yes, we can.', 'kind' => 'message', 'clientId' => 'a-1'])->assertNoContent();
    expect(eventsApp($token, 'GET', "/conversations/{$id}")->json('data.unreadCount'))->toBe(1)
        ->and(eventsApp($token, 'GET', '/events')->json('data.0.unreadMessages'))->toBe(1);
    $messages = eventsApp($token, 'GET', "/conversations/{$id}/messages")->assertJsonCount(2, 'data')->json('data');
    expect($messages[1])->toMatchArray(['sender' => 'agent', 'senderName' => $care->name, 'text' => 'Yes, we can.', 'clientId' => null]);

    commsStaff($care, 'GET', "/conversations/{$id}")->assertJsonPath('data.conversation.status', 'waiting')->assertJsonPath('data.messages.1.read', false);
    eventsApp($token, 'POST', "/conversations/{$id}/read", ['messageId' => $messages[1]['id']])->assertNoContent();
    eventsApp($token, 'POST', "/conversations/{$id}/read", ['messageId' => $messages[0]['id']])->assertNoContent(); // never moves back
    expect(eventsApp($token, 'GET', '/events')->json('data.0.unreadMessages'))->toBe(0);
    commsStaff($care, 'GET', "/conversations/{$id}")->assertJsonPath('data.messages.1.read', true);

    // Message text stays out of the audit log.
    expect(AuditLog::query()->get()->toJson())->not->toContain('live band');
});

it('never shows internal notes, calls or outside messages to the customer', function () {
    ['token' => $token, 'care' => $care, 'conversation' => $id] = commsScene();
    commsSay($token, $id, 'Hello')->assertCreated();
    foreach ([['kind' => 'internal_note'], ['kind' => 'call_log', 'channel' => 'phone'], ['kind' => 'message', 'channel' => 'whatsapp_manual']] as $i => $input) {
        commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => "Private {$i}", 'clientId' => "p-{$i}", ...$input])->assertNoContent();
    }

    commsStaff($care, 'GET', "/conversations/{$id}")->assertJsonCount(4, 'data.messages');
    $app = eventsApp($token, 'GET', "/conversations/{$id}/messages")->assertJsonCount(1, 'data')->getContent()
        .eventsApp($token, 'GET', '/conversations')->assertJsonPath('data.0.unreadCount', 0)->getContent();
    expect($app)->not->toContain('Private')
        ->and(DB::table('outbox_events')->where('type', 'message')->where('recipient_type', 'customer')->count())->toBe(0);
    commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => 'x', 'kind' => 'system'])->assertStatus(422);
});

it('stores a retried message once and checks its content', function () {
    ['token' => $token, 'conversation' => $id] = commsScene();
    $key = (string) Str::uuid();
    $first = commsSay($token, $id, 'Once', ['clientId' => $key])->assertCreated()->json('data.id');
    expect(commsSay($token, $id, 'Once', ['clientId' => $key])->json('data.id'))->toBe($first)
        ->and(Message::query()->count())->toBe(1);

    commsSay($token, $id, '   ')->assertStatus(422)->assertJsonPath('message', 'Type a message or attach a file.');
    commsSay($token, $id, str_repeat('a', 4001))->assertStatus(422);
    commsSay($token, $id, 'x', ['attachmentIds' => [(string) Str::ulid()]])->assertStatus(422);
    // A customer cannot pose as staff.
    commsSay($token, $id, 'note', ['kind' => 'internal_note', 'senderKind' => 'staff'])->assertCreated()->assertJsonPath('data.sender', 'customer')->assertJsonPath('data.kind', 'text');
});

it('keeps conversations to their own people', function () {
    $a = commsScene('9876543210');
    $b = commsScene('9876543211');
    commsSay($a['token'], $a['conversation'], 'Private to A')->assertCreated();

    foreach (['', '/messages'] as $path) {
        eventsApp($b['token'], 'GET', "/conversations/{$a['conversation']}{$path}")->assertNotFound();
    }
    commsSay($b['token'], $a['conversation'], 'hi')->assertNotFound();
    eventsApp($b['token'], 'POST', "/conversations/{$a['conversation']}/read")->assertNotFound();
    eventsApp($b['token'], 'GET', "/events/{$a['event']->id}/conversation")->assertNotFound();

    commsStaff($b['care'], 'GET', "/conversations/{$a['conversation']}")->assertNotFound();
    commsStaff($b['care'], 'POST', "/conversations/{$a['conversation']}/messages", ['text' => 'x'])->assertNotFound();
    commsStaff($b['care'], 'GET', '/conversations?search=Private')->assertJsonCount(0, 'data');
    commsStaff(staffUser(['operations_manager']), 'GET', "/conversations/{$a['conversation']}")->assertOk();
    commsStaff(staffUser(['accounts']), 'GET', '/conversations')->assertForbidden();

    $partner = partnersUserFor(partnersMake());
    commsPartner($partner, 'GET', "/conversations/{$a['conversation']}")->assertNotFound();
    commsPartner($partner, 'GET', '/conversations')->assertOk()->assertJsonCount(0, 'data');
    forgetGuards();
    $this->flushHeaders()->getJson('/api/v1/app/conversations')->assertUnauthorized();
});

it('shares files with the right side only', function () {
    ['token' => $token, 'care' => $care, 'conversation' => $id] = commsScene('9876543210');
    $other = commsScene('9876543211');
    forgetGuards();
    $photo = test()->withToken($token)->post('/api/v1/app/uploads', ['file' => UploadedFile::fake()->image('hall.jpg', 32, 32), 'purpose' => 'message_attachment'], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    commsSay($other['token'], $other['conversation'], 'stolen', ['attachmentIds' => [$photo]])->assertStatus(422);
    commsSay($token, $id, '', ['attachmentIds' => [$photo]])->assertCreated()->assertJsonPath('data.attachments.0.id', $photo);
    expect(Conversation::query()->find($id)->last_message_preview)->toBe('1 file');
    commsStaff($care, 'GET', "/conversations/{$id}")->assertJsonPath('data.messages.0.attachments.0.url', "/api/v1/admin/files/{$photo}");

    $internal = partnersAttachment('message_attachment', $care, 'internal');
    $forCustomer = partnersAttachment('message_attachment', $care, 'customer');
    commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => 'x', 'attachmentIds' => [$internal->id]])->assertStatus(422);
    eventsApp($token, 'GET', "/files/{$forCustomer->id}")->assertNotFound();
    commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => 'Menu', 'attachmentIds' => [$forCustomer->id]])->assertNoContent();
    commsStaff($care, 'POST', "/conversations/{$id}/messages", ['text' => 'Note', 'kind' => 'internal_note', 'attachmentIds' => [$internal->id]])->assertNoContent();
    eventsApp($token, 'GET', "/files/{$forCustomer->id}")->assertRedirect();
    eventsApp($token, 'GET', "/files/{$internal->id}")->assertNotFound();
    eventsApp($other['token'], 'GET', "/files/{$forCustomer->id}")->assertNotFound();
    expect(Attachment::query()->count())->toBe(3);
});

it('offers a general chat that the first person to answer picks up', function () {
    $s = commsScene();
    $id = eventsApp($s['token'], 'POST', '/conversations')->assertOk()->assertJsonPath('data.type', 'support')->assertJsonPath('data.agent', null)->json('data.id');
    expect(eventsApp($s['token'], 'POST', '/conversations')->json('data.id'))->toBe($id);
    // The customer already has an executive (from the event); clear that to test an open one.
    Customer::query()->update(['assigned_executive_id' => null]);
    commsSay($s['token'], $id, 'Do you cover Goa?')->assertCreated();

    $second = staffUser(['customer_care']);
    $third = staffUser(['customer_care']);
    commsStaff($third, 'GET', '/conversations/unread-count')->assertJsonPath('data.count', 1);
    commsStaff($second, 'POST', "/conversations/{$id}/messages", ['text' => 'We do.'])->assertNoContent();
    commsStaff($third, 'GET', "/conversations/{$id}")->assertNotFound();
    expect(eventsApp($s['token'], 'GET', "/conversations/{$id}")->json('data.agent.name'))->toBe($second->name);
});

it('has no conversation for a draft', function () {
    $token = customerSignIn()['token'];
    $draft = eventsAppDraft($token);
    eventsApp($token, 'GET', "/events/{$draft['id']}/conversation")->assertStatus(409);
    eventsApp($token, 'GET', '/conversations')->assertOk()->assertJsonCount(0, 'data');
});

it('lets staff open, assign and close conversations, following the event executive', function () {
    ['token' => $token, 'event' => $event, 'care' => $care, 'conversation' => $id] = commsScene();
    $open = fn ($user, array $extra = []) => commsStaff($user, 'POST', '/conversations', ['channel' => 'customer', 'customerId' => $event->customer_id, 'eventId' => $event->id, ...$extra]);
    expect($open($care)->assertOk()->json('data'))->toBe($id);
    commsStaff($care, 'GET', '/conversations')->assertJsonCount(1, 'data')->assertJsonPath('data.0.lastMessagePreview', 'Conversation started');
    $open($care, ['customerId' => customersMake()->id])->assertStatus(422);
    $open(staffUser(['customer_care']))->assertNotFound();
    $open($care, ['channel' => 'x'])->assertStatus(422);

    $colleague = staffUser(['customer_care']);
    commsStaff($care, 'POST', "/conversations/{$id}/assign", ['userId' => staffUser(['accounts'])->id])->assertStatus(422);
    commsStaff($care, 'POST', "/conversations/{$id}/assign", ['userId' => $colleague->id])->assertNoContent();
    commsStaff($colleague, 'GET', "/conversations/{$id}")->assertJsonPath('data.conversation.assigneeId', $colleague->id);
    commsStaff($colleague, 'POST', "/conversations/{$id}/status", ['status' => 'gone'])->assertStatus(422);
    commsStaff($colleague, 'POST', "/conversations/{$id}/status", ['status' => 'closed'])->assertNoContent();
    commsSay($token, $id, 'One more thing')->assertCreated();
    commsStaff($colleague, 'GET', "/conversations/{$id}")->assertJsonPath('data.conversation.status', 'open');

    $new = staffUser(['customer_care']);
    commsStaff(staffUser(), 'POST', '/events/assign', ['eventIds' => [$event->id], 'executiveId' => $new->id])->assertSuccessful();
    expect(eventsApp($token, 'GET', "/conversations/{$id}")->json('data.agent.id'))->toBe($new->id);
    commsStaff($colleague, 'GET', "/conversations/{$id}")->assertNotFound();
});

it('talks to partners on their own channel', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner);
    $manager = staffUser(['partner_relations']);

    $id = commsPartner($user, 'POST', '/conversations')->assertOk()->json('data');
    commsPartner($user, 'POST', "/conversations/{$id}/messages", ['text' => 'Which hall?', 'kind' => 'internal_note', 'clientId' => 'k1'])->assertNoContent();
    commsStaff($manager, 'GET', '/conversations?channel=partner&unread=true')->assertJsonPath('data.0.partnerName', $partner->business_name)->assertJsonPath('data.0.unreadForStaff', 1);
    commsStaff($manager, 'POST', "/conversations/{$id}/messages", ['text' => 'The big one'])->assertNoContent();
    commsStaff($manager, 'POST', "/conversations/{$id}/messages", ['text' => 'Slow to answer', 'kind' => 'internal_note'])->assertNoContent();

    commsPartner($user, 'GET', '/conversations/unread-count')->assertJsonPath('data.count', 1);
    commsPartner($user, 'GET', '/overview')->assertJsonPath('data.counts.unreadMessages', 1);
    $thread = commsPartner($user, 'GET', "/conversations/{$id}")->assertJsonPath('data.canSeeInternal', false)->assertJsonCount(2, 'data.messages');
    expect($thread->getContent())->not->toContain('Slow to answer');
    commsPartner($user, 'POST', "/conversations/{$id}/read")->assertNoContent();
    commsPartner($user, 'GET', '/conversations/unread-count')->assertJsonPath('data.count', 0);
    commsPartner(partnersUserFor(partnersMake()), 'GET', "/conversations/{$id}")->assertNotFound();

    expect(commsStaff($manager, 'POST', '/conversations', ['channel' => 'partner', 'partnerId' => $partner->id])->assertOk()->json('data'))->toBe($id);
});

it('moves conversations when customers are merged, joining the two general ones', function () {
    $staff = staffUser();
    $a = customersMake(['name' => 'Target']);
    $b = customersMake(['name' => 'Source']);
    $event = eventsCreate(['submit' => true], $staff, $b);
    $onEvent = Threads::forEvent($event);
    $into = Threads::general($a);
    $from = Threads::general($b);
    foreach ([[$into, 'one', 1], [$from, 'two', 2], [$into, 'three', 3], [$from, 'four', 4]] as [$c, $text, $minute]) {
        $this->travelTo(now()->startOfDay()->addMinutes($minute));
        commsStaff($staff, 'POST', "/conversations/{$c->id}/messages", ['text' => $text, 'clientId' => 'same'.$minute])->assertNoContent();
    }
    commsStaff($staff, 'POST', "/customers/{$a->id}/merge", ['sourceId' => $b->id, 'reason' => 'Same person'])->assertSuccessful();

    expect($onEvent->refresh()->customer_id)->toBe($a->id)
        ->and(Conversation::query()->find($from->id))->toBeNull()
        ->and($into->messages()->orderBy('seq')->pluck('text', 'seq')->all())->toBe([1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four'])
        ->and($into->refresh()->last_seq)->toBe(4)
        ->and($into->last_message_preview)->toBe('four');
});

it('manages message templates', function () {
    $care = staffUser(['customer_care']);
    expect(commsStaff($care, 'GET', '/message-templates')->assertOk()->json('data'))->toHaveCount(5);
    commsStaff($care, 'POST', '/message-templates', ['id' => '', 'name' => '', 'body' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['name', 'body']]);
    $id = commsStaff($care, 'POST', '/message-templates', ['name' => 'Hi', 'body' => 'Hello {name}', 'channel' => 'customer'])->assertCreated()->json('data.id');
    commsStaff($care, 'PUT', "/message-templates/{$id}", ['name' => 'Hi', 'body' => 'Hey {name}', 'channel' => 'any'])->assertOk()->assertJsonPath('data.body', 'Hey {name}');
});
