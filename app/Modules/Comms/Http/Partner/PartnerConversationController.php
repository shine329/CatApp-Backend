<?php

declare(strict_types=1);

namespace App\Modules\Comms\Http\Partner;

use App\Modules\Comms\Actions\MarkRead;
use App\Modules\Comms\Actions\SendMessage;
use App\Modules\Comms\Http\ConversationPresenter;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Support\ConversationAccess;
use App\Modules\Comms\Support\Sender;
use App\Modules\Comms\Support\Threads;
use App\Modules\Comms\Support\Unread;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The partner's conversations with CatApp, `/api/v1/partner/conversations`. Never a customer's. */
final class PartnerConversationController
{
    public function index(Request $request): JsonResponse
    {
        $list = Conversation::query()->with(ConversationPresenter::WITH)
            ->where('channel', Conversation::PARTNER)->where('partner_id', $this->partnerId($request))
            ->whereNotNull('last_message_at')
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(200)->get();

        return ApiResponse::data(ConversationPresenter::console($list, 'partner'));
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return ApiResponse::data(['count' => Unread::forPartner($this->partnerId($request))]);
    }

    /** `POST /partner/conversations` → the id of the partner's general conversation. */
    public function store(Request $request): JsonResponse
    {
        return ApiResponse::data(Threads::forPartner(ServicePartner::query()->findOrFail($this->partnerId($request)))->id);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::data(ConversationPresenter::thread(ConversationAccess::forPartner($id, $this->partnerId($request)), 'partner'));
    }

    public function send(Request $request, string $id, SendMessage $send): JsonResponse
    {
        $c = ConversationAccess::forPartner($id, $this->partnerId($request));
        $send($c, Sender::user($this->user($request)), $request->only(['text', 'attachmentIds', 'clientId']));

        return ApiResponse::noContent();
    }

    public function read(Request $request, string $id): JsonResponse
    {
        MarkRead::handle(ConversationAccess::forPartner($id, $this->partnerId($request)), 'partner', $request->input('messageId'));

        return ApiResponse::noContent();
    }

    private function partnerId(Request $request): string
    {
        return $this->user($request)->partner_id ?? throw ConversationAccess::notFound();
    }

    private function user(Request $request): User
    {
        $user = $request->user('partner');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
