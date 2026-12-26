<?php

declare(strict_types=1);

namespace App\Modules\Comms\Http\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Comms\Actions\MarkRead;
use App\Modules\Comms\Actions\OpenConversation;
use App\Modules\Comms\Actions\SendMessage;
use App\Modules\Comms\Http\ConversationPresenter;
use App\Modules\Comms\Models\Conversation;
use App\Modules\Comms\Support\ConversationAccess;
use App\Modules\Comms\Support\Sender;
use App\Modules\Comms\Support\Unread;
use App\Modules\Customers\Support\StaffDirectory;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff inbox, `/api/v1/admin/conversations` (`comms.view`). Visibility: `ConversationAccess`. */
final class ConversationController
{
    private const LIMIT = 200;

    /** `GET /admin/conversations?channel=&status=&unread=&assignedToMe=&eventId=&search=`, newest first. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $q = ConversationAccess::started(ConversationAccess::staffScope(Conversation::query(), $user))->with(ConversationPresenter::WITH);

        $channel = $request->query('channel');
        $status = $request->query('status');
        $eventId = $request->query('eventId');
        $search = $request->query('search');
        $q->when(is_string($channel) && $channel !== '', fn (Builder $q) => $q->where('channel', $channel))
            ->when(is_string($status) && $status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when(is_string($eventId) && $eventId !== '', fn (Builder $q) => $q->where('event_id', $eventId))
            ->when($request->boolean('assignedToMe'), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('assignee_id', $user->id)
                ->orWhere(fn (Builder $e) => $e->whereNull('assignee_id')->whereHas('event', fn ($ev) => $ev->where('assigned_executive_id', $user->id)))))
            ->when($request->boolean('unread'), fn (Builder $q) => $q->whereIn('id', Unread::query('staff')->select('c.id')));
        if (is_string($search) && trim($search) !== '') {
            $like = '%'.addcslashes(mb_substr(trim($search), 0, 100), '%_\\').'%';
            $q->where(fn (Builder $w) => $w
                ->whereHas('customer', fn ($c) => $c->where('name', 'ilike', $like))
                ->orWhereHas('partner', fn ($p) => $p->where('business_name', 'ilike', $like))
                ->orWhereHas('event', fn ($e) => $e->where('reference', 'ilike', $like)->orWhere('name', 'ilike', $like))
                ->orWhereHas('messages', fn ($m) => $m->where('text', 'ilike', $like)));
        }

        return ApiResponse::data(ConversationPresenter::console(
            $q->orderByRaw('coalesce(last_message_at, created_at) desc')->orderByDesc('id')->limit(self::LIMIT)->get(),
            'staff',
        ));
    }

    /** `GET /admin/conversations/unread-count` → unread messages in this user's own (or nobody's) conversations. */
    public function unreadCount(Request $request): JsonResponse
    {
        return ApiResponse::data(['count' => Unread::forStaff($this->user($request))]);
    }

    /** `POST /admin/conversations` → the conversation id. */
    public function store(Request $request, OpenConversation $open): JsonResponse
    {
        return ApiResponse::data($open($request->only(['channel', 'customerId', 'partnerId', 'eventId', 'serviceRequestId']), $this->user($request))->id);
    }

    /** `GET /admin/conversations/{id}` → `ConversationThread`. */
    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::data(ConversationPresenter::thread(ConversationAccess::forStaff($id, $this->user($request)), 'staff'));
    }

    /** `POST /admin/conversations/{id}/messages` `{text, kind?, channel?, attachmentIds?, clientId}` */
    public function send(Request $request, string $id, SendMessage $send): JsonResponse
    {
        $user = $this->user($request);
        $send(ConversationAccess::forStaff($id, $user), Sender::user($user), $request->only(['text', 'kind', 'channel', 'attachmentIds', 'clientId']));

        return ApiResponse::noContent();
    }

    /** `POST /admin/conversations/{id}/read` `{messageId?}` */
    public function read(Request $request, string $id): JsonResponse
    {
        MarkRead::handle(ConversationAccess::forStaff($id, $this->user($request)), 'staff', $request->input('messageId'));

        return ApiResponse::noContent();
    }

    /** `POST /admin/conversations/{id}/assign` `{userId}` */
    public function assign(Request $request, string $id): JsonResponse
    {
        $c = ConversationAccess::forStaff($id, $this->user($request));
        $assignee = StaffDirectory::requireActiveInternal($request->input('userId'), 'userId');
        if (! $assignee->hasAnyPermission('comms.view')) {
            throw Errors::invalid(['userId' => ["{$assignee->name} does not have access to messages."]], "{$assignee->name} does not have access to messages.");
        }
        $before = $c->handler();
        if ($before?->id !== $assignee->id) {
            $c->update(['assignee_id' => $assignee->id]);
            Audit::record('conversation.assigned', $c, before: ['assignee' => $before?->name], after: ['assignee' => $assignee->name], entityLabel: $c->event?->reference);
        }

        return ApiResponse::noContent();
    }

    /** `POST /admin/conversations/{id}/status` `{status}` */
    public function status(Request $request, string $id): JsonResponse
    {
        $c = ConversationAccess::forStaff($id, $this->user($request));
        $status = $request->input('status');
        if (! is_string($status) || ! in_array($status, Conversation::STATUSES, true)) {
            throw Errors::invalid(['status' => ['Choose open, waiting or closed.']]);
        }
        if ($c->status !== $status) {
            $before = $c->status;
            $c->update(['status' => $status]);
            Audit::record('conversation.status_changed', $c, before: ['status' => $before], after: ['status' => $status], entityLabel: $c->event?->reference);
        }

        return ApiResponse::noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
