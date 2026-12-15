<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `Role`.
 *
 * @property Role $resource
 */
final class RoleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'key' => $r->key,
            'name' => $r->name,
            'description' => $r->description,
            'permissions' => $r->permissionKeys(),
            'system' => $r->system,
            'workspace' => $r->workspace->value,
            'version' => $r->version,
        ];
    }
}
