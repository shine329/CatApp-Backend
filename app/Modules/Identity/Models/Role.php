<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Domain\Workspace;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $key
 * @property string $name
 * @property string $description
 * @property Workspace $workspace
 * @property bool $system
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Role extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'roles';

    protected $guarded = ['id', 'version'];

    protected function casts(): array
    {
        return [
            'workspace' => Workspace::class,
            'system' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        /** @var list<string> $keys */
        $keys = DB::table('role_permissions')->where('role_id', $this->id)->orderBy('permission')->pluck('permission')->all();

        return $keys;
    }

    /** @param list<string> $permissions */
    public function syncPermissions(array $permissions): void
    {
        DB::table('role_permissions')->where('role_id', $this->id)->delete();
        foreach (array_unique($permissions) as $p) {
            DB::table('role_permissions')->insert(['role_id' => $this->id, 'permission' => $p]);
        }
    }
}
