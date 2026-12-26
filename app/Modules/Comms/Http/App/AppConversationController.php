<?php

declare(strict_types=1);

namespace App\Modules\Comms\Http\App;

use App\Modules\Comms\Actions\MarkRead;
use App\Modules\Comms\Actions\SendMessage;
use App\Modules\Comms\Http\ConversationPresenter;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Support\ConversationAccess;
use App\Modules\Comms\Support\Sender;
use App\Modules\Comms\Support\Threads;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Notifications\Support\CustomerNotifications;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chat in the customer app, `/api/v1/app` (design § 5.3). One conversation
 * per submitted event plus one general one. Another customer's conversation
 * is 404. New messages are found by asking again; a phone alert only says there is one.
 */
final class AppConversationController
{
    public function __construct(private readonly AppEventAccess $access) {}

    /** `GET /app/conversations`: every submitted event's conversation and the general one once used, newest first. */
    public function index(Request $request): JsonResponse
    {
        $customer = $this->access->customer($this->account($request));
        if ($customer === null) {
            return ApiResponse::data([]);
        }
        /** @var array<string, string> $missing */
        $missing = Event::query()->where('customer_id', $customer->id)->where('is_draft', false)
            ->whereNotIn('id', Conversation::query()->select('event_id')->where('customer_id', $customer->id)->whereNotNull('event_id'))
            ->pluck('customer_id', 'id')->all();
        Threads::ensureForEvents($missing);

        $list = Conversation::query()->with(ConversationPresenter::WITH)
            ->where('customer_id', $customer->id)
            ->where(fn ($q) => $q->whereNotNull('event_id')->orWhereNotNull('last_message_at'))
            ->orderByRaw('coalesce(last_message_at, created_at) desc')->orderByDesc('id')
            ->limit(200)->get();

        return ApiResponse::data(ConversationPresenter::app($list));
    }

    /** `POST /app/conversations`: the customer's general conversation with CatApp (created on first use). */
    public function general(Request $request): JsonResponse
    {
        $customer = $this->access->customer($this->account($request))
            ?? throw Errors::conflict('Complete your profile before you message us.');

        return $this->one(Threads::general($customer));
    }

    /** `GET /app/events/{id}/conversation` */
    public function forEvent(Request $request, string $id): JsonResponse
    {
        $event = $this->access->findOrFail($this->account($request), $id);
        if ($event->is_draft) {
            throw Errors::conflict('Submit your event request first, then you can message us about it.');
        }

        return $this->one(Threads::forEvent($event));
    }

    /** `GET /app/conversations/{id}` */
    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->find($request, $id)[0]);
    }

    /** `GET /app/conversations/{id}/messages`: the newest 500, oldest first. */
    public function messages(Request $request, string $id): JsonResponse
    {
        return ApiResponse::data(ConversationPresenter::appMessages($this->find($request, $id)[0]));
    }

    /** `POST /app/conversations/{id}/messages` `{clientId, text, attachmentIds?, kind?}` */
    public function send(Request $request, string $id, SendMessage $send): JsonResponse
    {
        [$c, $customer] = $this->find($request, $id);
        $message = $send($c, Sender::customer($customer, $this->account($request)), [
            'text' => $request->input('text'),
            'attachmentIds' => $request->input('attachmentIds'),
            'clientId' => $request->input('clientId'),
            'topic' => $request->input('kind'),
        ]);

        return ApiResponse::created(ConversationPresenter::appMessage($c, $message));
    }

    /** `POST /app/conversations/{id}/read` `{messageId?}` */
    public function read(Request $request, string $id): JsonResponse
    {
        [$c, $customer] = $this->find($request, $id);
        MarkRead::handle($c, 'customer', $request->input('messageId'));
        if ($c->refresh()->customer_read_seq >= $c->last_seq) {
            CustomerNotifications::conversationRead($customer->id, $c->id);
        }

        return ApiResponse::noContent();
    }

    private function one(Conversation $c): JsonResponse
    {
        $c->loadMissing(ConversationPresenter::WITH);

        return ApiResponse::data(ConversationPresenter::app([$c])[0]);
    }

    /** @return array{0: Conversation, 1: Customer} */
    private function find(Request $request, string $id): array
    {
        $customer = $this->access->customer($this->account($request)) ?? throw ConversationAccess::notFound();

        return [ConversationAccess::forCustomer($id, $customer), $customer];
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
