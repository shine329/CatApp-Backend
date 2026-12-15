<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Domain\Permissions;
use App\Modules\Identity\Models\Role;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Role and permission catalogue for the staff console. Editing roles and
 * users lives in RoleController and UserController (M1).
 */
final class AccessController
{
    /** `GET /admin/permissions` */
    public function permissions(): JsonResponse
    {
        $list = [];
        foreach (Permissions::ALL as $key => $label) {
            $list[] = ['key' => $key, 'label' => $label];
        }

        return ApiResponse::data($list);
    }

    /** `GET /admin/roles` — console `Role[]`. */
    public function roles(Request $request): JsonResponse
    {
        $roles = Role::query()->orderBy('created_at')->orderBy('key')->get()
            ->map(fn (Role $r): array => (new RoleResource($r))->toArray($request))
            ->all();

        return ApiResponse::data($roles);
    }
}
