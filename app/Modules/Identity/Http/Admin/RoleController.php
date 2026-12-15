<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Actions\SaveRole;
use App\Modules\Identity\Models\Role;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RoleController
{
    /** `PUT /admin/roles/{key}` — optional If-Unmodified-Since-Version. */
    public function update(Request $request, string $key, SaveRole $save): JsonResponse
    {
        $role = Role::query()->where('key', $key)->first();
        abort_if($role === null, 404, 'Role not found.');
        VersionCheck::assert($request, $role);

        return ApiResponse::data(new RoleResource($save($role, $request->all())));
    }
}
