<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use App\Modules\Events\Support\JsonObject;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A staff user's saved list filter (console `SavedFilter`).
 *
 * @property string $id
 * @property string $user_id
 * @property string $screen
 * @property string $name
 * @property array<string, string> $params
 * @property Carbon|null $created_at
 */
class SavedFilter extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'saved_filters';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['params' => JsonObject::class];
    }

    /** @return array<string, mixed> */
    public function toConsole(): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'screen' => $this->screen,
            'name' => $this->name,
            'params' => (object) $this->params,
        ];
    }
}
