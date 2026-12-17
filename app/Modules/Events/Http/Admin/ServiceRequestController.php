<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Actions\Admin\CancelService;
use App\Modules\Events\Actions\Admin\UpdateRequirements;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Queries\ServiceRequestList;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `/api/v1/admin/service-requests` (M1 spec § 6.5; `overdueInvitations` from M2 § 7.6). */
final class ServiceRequestController
{
    public function index(Request $request, ServiceRequestList $list): JsonResponse
    {
        $page = $list->paginate(ListQuery::from($request), $this->viewer($request));
        /** @var list<ServiceRequest> $items */
        $items = $page->items();
        $views = ServiceRequestPresenter::views($items);
        $overdue = ServiceRequestList::overdueInvitationCounts(array_map(fn (ServiceRequest $sr): string => $sr->id, $items));

        $rows = [];
        foreach ($items as $i => $sr) {
            $e = $sr->event;
            $rows[] = array_filter([
                ...$views[$i],
                'eventReference' => $e->reference ?? '',
                'eventName' => $e->name,
                'eventDate' => $e->dateString(),
                'executive' => UserRef::of($e->executive),
                'overdueInvitations' => $overdue[$sr->id] ?? 0,
            ], fn ($v) => $v !== null);
        }

        return new JsonResponse(['data' => $rows, 'meta' => ApiResponse::meta($page)]);
    }

    public function requirements(Request $request, string $id, UpdateRequirements $update): JsonResponse
    {
        $update($request, $id, $this->viewer($request));

        return ApiResponse::noContent();
    }

    public function cancel(Request $request, string $id, CancelService $cancel): JsonResponse
    {
        $cancel($id, $request->input('reason'), $this->viewer($request));

        return ApiResponse::noContent();
    }

    private function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
