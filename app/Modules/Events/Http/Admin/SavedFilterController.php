<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Events\Actions\Admin\SavedFilters;
use App\Modules\Events\Models\SavedFilter;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `/api/v1/admin/saved-filters` (console `SavedFilter`): the caller's own filters only. */
final class SavedFilterController
{
    public function index(Request $request): JsonResponse
    {
        $screen = $request->query('screen');

        $filters = SavedFilter::query()
            ->where('user_id', $this->viewer($request)->id)
            ->when(is_string($screen) && $screen !== '', fn ($q) => $q->where('screen', $screen))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return ApiResponse::data(array_values($filters->map(fn (SavedFilter $f): array => $f->toConsole())->all()));
    }

    public function store(Request $request, SavedFilters $filters): JsonResponse
    {
        $filter = $filters->save($this->viewer($request), $request->input('screen'), $request->input('name'), $request->input('params'));

        return ApiResponse::created($filter->toConsole());
    }

    public function destroy(Request $request, string $id, SavedFilters $filters): JsonResponse
    {
        $filters->delete($this->viewer($request), $id);

        return ApiResponse::noContent();
    }

    private function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
