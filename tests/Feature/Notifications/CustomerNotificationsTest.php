<?php

declare(strict_types=1);

use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\Device;
use App\Modules\Notifications\Push\CustomerPush;
use App\Modules\Notifications\Push\FcmSender;
use App\Modules\Notifications\Push\PushResult;
use App\Modules\Notifications\Push\PushSender;
use App\Modules\Notifications\Support\CustomerNotifications;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

beforeEach(fn () => eventsSeed());

final class NotificationsFakePush implements PushSender
{
    public PushResult $result = PushResult::Sent;

    /** @var list<array{target: string, title: string, body: string, data: array<string, string>, tag: string}> */
    public array $sent = [];

    public function enabled(): bool
    {
        return true;
    }

    public function send(string $target, string $title, string $body, array $data, string $tag): PushResult
    {
        $this->sent[] = compact('target', 'title', 'body', 'data', 'tag');

        return $this->result;
    }
}

function notificationsFakePush(): NotificationsFakePush
{
    $fake = new NotificationsFakePush;
    app()->instance(PushSender::class, $fake);

    return $fake;
}

function notificationsRegister(string $token, string $fid = 'fid-1'): void
{
    eventsApp($token, 'POST', '/devices', ['fcmToken' => $fid, 'platform' => 'android'], ['Idempotency-Key' => (string) Str::uuid()])->assertSuccessful();
}

/** A throwaway key, made for this run. */
function notificationsServiceAccount(): string
{
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $conf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (is_file($conf)) {
        $options['config'] = $conf;
    }
    $key = openssl_pkey_new($options);
    expect($key)->not->toBeFalse();
    openssl_pkey_export($key, $pem, null, $options);

    return (string) json_encode(['project_id' => 'demo', 'client_email' => 'push@demo.test', 'private_key' => $pem]);
}

it('lists, opens and reads the customer’s own notifications', function () {
    ['token' => $token, 'event' => $event, 'care' => $care, 'conversation' => $chat] = commsScene();
    $other = commsScene('9123456780');

    $list = eventsApp($token, 'GET', '/notifications')->assertOk()->assertJsonCount(1, 'data')->json('data');
    expect($list[0])->toMatchArray(['type' => 'careAssigned', 'read' => false, 'deepLink' => "/events/{$event->id}", 'eventId' => $event->id]);

    eventsApp($other['token'], 'POST', "/notifications/{$list[0]['id']}/read")->assertNotFound();
    eventsApp($token, 'POST', "/notifications/{$list[0]['id']}/read")->assertNoContent();
    eventsApp($token, 'POST', "/notifications/{$list[0]['id']}/read")->assertNoContent();
    expect(eventsApp($token, 'GET', '/notifications')->json('data.0.read'))->toBeTrue();

    // Reading the chat reads its notifications.
    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Hello', 'kind' => 'message', 'clientId' => 'n-1'])->assertNoContent();
    expect(eventsApp($token, 'GET', '/notifications')->json('data.0'))->toMatchArray(['type' => 'message', 'body' => 'Hello', 'read' => false, 'deepLink' => "/events/{$event->id}/chat"]);
    eventsApp($token, 'POST', "/conversations/{$chat}/read")->assertNoContent();
    expect(eventsApp($token, 'GET', '/notifications')->json('data.0.read'))->toBeTrue();

    eventsApp($other['token'], 'POST', '/notifications/read-all')->assertNoContent();
    expect(eventsApp($other['token'], 'GET', '/notifications')->json('data.0.read'))->toBeTrue();
    forgetGuards();
    test()->flushHeaders()->getJson('/api/v1/app/notifications')->assertUnauthorized();
});

it('alerts the signed-in phone once, without the text staff typed', function () {
    ['token' => $token, 'event' => $event, 'care' => $care, 'conversation' => $chat] = commsScene();
    $push = notificationsFakePush();
    notificationsRegister($token);

    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Call me on 9000000001', 'kind' => 'message', 'clientId' => 'n-1'])->assertNoContent();
    $row = DB::table('outbox_events')->where('type', 'message')->sole();
    expect($push->sent)->toHaveCount(1)
        ->and($push->sent[0])->toBe([
            'target' => 'fid-1',
            'title' => 'New message from CatApp',
            'body' => 'Open CatApp to read it.',
            'data' => ['type' => 'message', 'notificationId' => $row->id, 'link' => "/events/{$event->id}/chat", 'eventId' => $event->id],
            'tag' => "chat-{$chat}",
        ])
        ->and($row->dispatched_at)->not->toBeNull();
    app(CustomerPush::class)->deliver($row->id);
    expect($push->sent)->toHaveCount(1);

    // Internal notes are nobody's news.
    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Difficult', 'kind' => 'internal_note', 'clientId' => 'n-2'])->assertNoContent();
    expect($push->sent)->toHaveCount(1);
});

it('respects the message switch but keeps the notification', function () {
    ['token' => $token, 'event' => $event, 'care' => $care, 'conversation' => $chat] = commsScene();
    $push = notificationsFakePush();
    notificationsRegister($token);
    DB::table('customers')->where('id', $event->customer_id)->update(['app_notification_preferences' => json_encode(['messages' => false])]);

    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Hi', 'kind' => 'message', 'clientId' => 'n-1'])->assertNoContent();
    expect($push->sent)->toBe([])
        ->and(eventsApp($token, 'GET', '/notifications')->json('data.0.type'))->toBe('message');
});

it('stops alerting after sign-out and forgets an app that was removed', function () {
    ['token' => $token, 'care' => $care, 'conversation' => $chat] = commsScene();
    $push = notificationsFakePush();
    notificationsRegister($token);

    $push->result = PushResult::Gone;
    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Hi', 'kind' => 'message', 'clientId' => 'n-1'])->assertNoContent();
    expect(Device::query()->sole()->fcm_token)->toBeNull();

    notificationsRegister($token, 'fid-2');
    eventsApp($token, 'POST', '/auth/logout')->assertNoContent();
    expect(Device::query()->sole()->fcm_token)->toBeNull();
    commsStaff($care, 'POST', "/conversations/{$chat}/messages", ['text' => 'Again', 'kind' => 'message', 'clientId' => 'n-2'])->assertNoContent();
    expect($push->sent)->toHaveCount(1);
});

it('sends nothing for a write that was rolled back', function () {
    ['token' => $token, 'event' => $event] = commsScene();
    $push = notificationsFakePush();
    notificationsRegister($token);
    try {
        DB::transaction(function () use ($event): void {
            Outbox::toCustomer('careAssigned', $event->customer_id, 'T', 'B', null, 'rolled-back');
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    app()->terminate();
    expect($push->sent)->toBe([]);
});

it('turns stored links into app routes', function () {
    $p = ['eventId' => 'e1'];
    expect(CustomerNotifications::deepLink('bookingConfirmed', '/bookings/b1', $p))->toBe('/events/e1/bookings/b1')
        ->and(CustomerNotifications::deepLink('reviewRequest', '/bookings/b1', $p))->toBe('/events/e1/bookings/b1/review')
        ->and(CustomerNotifications::deepLink('quotationPublished', '/proposals/p1', $p))->toBe('/events/e1/proposals/p1')
        ->and(CustomerNotifications::deepLink('quotationPublished', '/proposals/p1', []))->toBeNull()
        ->and(CustomerNotifications::deepLink('careAssigned', '/events/e1', $p))->toBe('/events/e1');
});

it('talks to Firebase with a cached access token', function () {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at-1', 'expires_in' => 3599, 'token_type' => 'Bearer']),
        'fcm.googleapis.com/*' => Http::sequence()
            ->push(['name' => 'projects/demo/messages/1'])
            ->push(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404)
            ->push([], 503)->push(['name' => 'projects/demo/messages/2'])
            ->push(['error' => ['code' => 404, 'status' => 'NOT_FOUND']], 404),
    ]);
    $account = notificationsServiceAccount();
    $sender = new FcmSender(base64_encode($account));
    $send = fn (): PushResult => $sender->send('fid-1', 'Title', 'Body', ['type' => 'message'], 'tag-1');

    expect($sender->enabled())->toBeTrue()
        ->and($send())->toBe(PushResult::Sent)
        ->and($send())->toBe(PushResult::Gone)
        ->and($send())->toBe(PushResult::Sent) // one retry on a 503
        ->and($send())->toBe(PushResult::Failed); // e.g. a wrong project: keep the phone

    Http::assertSentCount(6);
    Http::assertSent(function (Request $r) use ($account): bool {
        if (! str_contains($r->url(), 'oauth2')) {
            return false;
        }
        [$h, $c, $s] = explode('.', (string) $r['assertion']);
        $decode = fn (string $v): string => (string) base64_decode(strtr($v, '-_', '+/'));
        $public = openssl_pkey_get_details(openssl_pkey_get_private(json_decode($account, true)['private_key']))['key'];
        $claims = json_decode($decode($c), true);

        return openssl_verify("{$h}.{$c}", $decode($s), $public, OPENSSL_ALGO_SHA256) === 1
            && $claims['iss'] === 'push@demo.test' && $claims['exp'] - $claims['iat'] === 3600;
    });
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://fcm.googleapis.com/v1/projects/demo/messages:send'
        && $r->hasHeader('Authorization', 'Bearer at-1')
        && $r['message']['fid'] === 'fid-1' && $r['message']['android']['notification']['channel_id'] === 'catapp_updates');
});

it('is off without a usable key', function () {
    Log::spy();
    expect((new FcmSender(null))->enabled())->toBeFalse()
        ->and((new FcmSender(' '))->enabled())->toBeFalse()
        ->and((new FcmSender('not json'))->enabled())->toBeFalse();
    Log::shouldHaveReceived('warning')->once();
});
