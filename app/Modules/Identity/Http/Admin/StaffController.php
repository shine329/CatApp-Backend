<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class StaffController
{
    /**
     * `GET /admin/staff` — `StaffRef[]` (`{ id, name, avatarColor, title?, roles }`)
     * of active internal users, by name (mock `staffList`). Any staff user.
     */
    public function index(): JsonResponse
    {
        $users = User::query()
            ->where('workspace', Workspace::Internal->value)
            ->where('status', UserStatus::Active->value)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'avatar_color', 'title']);

        $roles = [];
        foreach (DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('user_roles.user_id', $users->pluck('id')->all())
            ->orderBy('roles.key')
            ->get(['user_roles.user_id', 'roles.key']) as $row) {
            $roles[(string) $row->user_id][] = (string) $row->key;
        }

        return ApiResponse::data($users->map(fn (User $u): array => array_filter([
            'id' => $u->id,
            'name' => $u->name,
            'avatarColor' => $u->avatar_color,
            'title' => $u->title,
            'roles' => $roles[$u->id] ?? [],
        ], fn ($v) => $v !== null))->values()->all());
    }
}
