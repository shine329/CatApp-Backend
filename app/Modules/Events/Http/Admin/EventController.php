<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Events\Actions\Admin\AddEventAttachment;
use App\Modules\Events\Actions\Admin\AddEventNote;
use App\Modules\Events\Actions\Admin\AddService;
use App\Modules\Events\Actions\Admin\AssignEvents;
use App\Modules\Events\Actions\Admin\CancelEvent;
use App\Modules\Events\Actions\Admin\CloseEvent;
use App\Modules\Events\Actions\Admin\CreateEventOnBehalf;
use App\Modules\Events\Actions\Admin\EscalateEvent;
use App\Modules\Events\Actions\Admin\ExportEvents;
use App\Modules\Events\Actions\Admin\SetClarification;
use App\Modules\Events\Actions\Admin\SubmitStaffDraft;
use App\Modules\Events\Actions\Admin\UpdateEvent;
use App\Modules\Events\Actions\Admin\VerifyRequirements;
use App\Modules\Events\Queries\EventList;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Staff event endpoints, `/api/v1/admin/events` (M1 spec § 6.5). */
final class EventController
{
    public function index(Request $request, EventList $list): JsonResponse
    {
        $page = $list->paginate(ListQuery::from($request), $this->viewer($request));

        return new JsonResponse([
            'data' => EventRowPresenter::rows($page->items()),
            'meta' => ApiResponse::meta($page),
        ]);
    }

    public function export(Request $request, ExportEvents $export): Response
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->query();
        $csv = $export(ListQuery::from($request), $filters, $this->viewer($request));

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="events.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function show(Request $request, string $id, EventVisibility $visibility): JsonResponse
    {
        $viewer = $this->viewer($request);
        $event = $visibility->findOrFail($id, $viewer);

        return ApiResponse::data(WorkspacePresenter::present($event, $viewer));
    }

    public function store(Request $request, CreateEventOnBehalf $create): JsonResponse
    {
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();
        $event = $create($body, $this->viewer($request));

        return ApiResponse::created(CatEventPresenter::present($event));
    }

    public function update(Request $request, string $id, UpdateEvent $update): JsonResponse
    {
        $event = $update($request, $id, $this->viewer($request));

        return ApiResponse::data(CatEventPresenter::present($event));
    }

    public function submit(Request $request, string $id, SubmitStaffDraft $submit): JsonResponse
    {
        $event = $submit($id, $this->viewer($request));

        return ApiResponse::data(CatEventPresenter::present($event));
    }

    public function assign(Request $request, AssignEvents $assign): JsonResponse
    {
        $assign($request->input('eventIds'), $request->input('executiveId'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function verify(Request $request, string $id, VerifyRequirements $verify): JsonResponse
    {
        $verify($id, $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function clarification(Request $request, string $id, SetClarification $set): JsonResponse
    {
        $set($id, $request->input('serviceRequestId'), $request->input('open'), $request->input('message'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function note(Request $request, string $id, AddEventNote $add): JsonResponse
    {
        $add($id, $request->input('text'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function attachment(Request $request, string $id, AddEventAttachment $add): JsonResponse
    {
        $add($id, $request->input('id'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function escalate(Request $request, string $id, EscalateEvent $escalate): JsonResponse
    {
        $escalate($id, $request->input('reason'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function cancel(Request $request, string $id, CancelEvent $cancel): JsonResponse
    {
        $cancel->byStaff($id, $request->input('reason'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function close(Request $request, string $id, CloseEvent $close): JsonResponse
    {
        $close($id, $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function addService(Request $request, string $eventId, AddService $add): JsonResponse
    {
        $sr = $add($eventId, $request->input('serviceCategoryId'), $request->input('answers'), $request->input('notes'), $this->viewer($request));

        return ApiResponse::created(ServiceRequestPresenter::views([$sr])[0]);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
