<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\App;

use App\Modules\Events\Actions\App\AppEventCommands;
use App\Modules\Events\Actions\App\CreateAppDraft;
use App\Modules\Events\Actions\App\DeleteAppDraft;
use App\Modules\Events\Actions\App\SaveAppDraft;
use App\Modules\Events\Actions\App\SubmitAppEvent;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Customer event endpoints, `/api/v1/app/events` (M1 spec § 6.6). */
final class EventController
{
    public const ACTIVITY_LIMIT = 200;

    public function __construct(private readonly AppEventAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $customer = $this->access->customer($account);
        if ($customer === null) {
            return ApiResponse::data([]);
        }

        $events = Event::query()
            ->with(['category', 'serviceRequests'])
            ->where('customer_id', $customer->id)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();
        $links = EventAttachments::forEvents(array_values($events->map(fn (Event $e): string => $e->id)->all()), customerVisibleOnly: true);

        return ApiResponse::data(array_values($events->map(
            fn (Event $e): array => AppEventPresenter::summary($e, $account->id, $links[$e->id] ?? []),
        )->all()));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::data(AppEventPresenter::event($this->access->findOrFail($account, $id), $account->id));
    }

    public function store(Request $request, CreateAppDraft $create): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::created(AppEventPresenter::event($create($account, $request->input('categoryId')), $account->id));
    }

    public function update(Request $request, string $id, SaveAppDraft $save): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::data(AppEventPresenter::event($save($request, $account, $id), $account->id));
    }

    public function destroy(Request $request, string $id, DeleteAppDraft $delete): JsonResponse
    {
        $delete($this->account($request), $id);

        return ApiResponse::noContent();
    }

    public function submit(Request $request, string $id, SubmitAppEvent $submit): JsonResponse
    {
        $account = $this->account($request);
        $event = $submit($account, $id);

        return ApiResponse::data([
            'event' => AppEventPresenter::event($event, $account->id),
            'serviceRequests' => AppEventPresenter::serviceRequests($event),
        ]);
    }

    public function serviceRequests(Request $request, string $id): JsonResponse
    {
        $event = $this->access->findOrFail($this->account($request), $id);

        return ApiResponse::data(AppEventPresenter::serviceRequests($event));
    }

    public function activity(Request $request, string $id): JsonResponse
    {
        $account = $this->account($request);
        $event = $this->access->findOrFail($account, $id);
        $customerId = $event->customer_id;

        $entries = ActivityEntry::query()
            ->where('event_id', $event->id)
            ->where('internal', false)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_LIMIT)
            ->get();

        return ApiResponse::data(array_values($entries->map(fn (ActivityEntry $a): array => AppEventPresenter::activity($a, $customerId))->all()));
    }

    public function addAttachments(Request $request, string $id, AppEventCommands $commands): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::data(AppEventPresenter::event($commands->addAttachments($account, $id, $request->input('attachmentIds')), $account->id));
    }

    public function removeAttachment(Request $request, string $id, string $attachmentId, AppEventCommands $commands): JsonResponse
    {
        $account = $this->account($request);

        return ApiResponse::data(AppEventPresenter::event($commands->removeAttachment($account, $id, $attachmentId), $account->id));
    }

    public function alternativeDates(Request $request, string $id, AppEventCommands $commands): JsonResponse
    {
        $commands->alternativeDates($this->account($request), $id, $request->input('dates'), $request->input('note'));

        return ApiResponse::noContent();
    }

    public function cancellationRequest(Request $request, string $id, AppEventCommands $commands): JsonResponse
    {
        $commands->requestCancellation($this->account($request), $id, $request->input('reason'));

        return ApiResponse::noContent();
    }

    private function account(Request $request): CustomerAccount
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return $account;
    }
}
