<?php

declare(strict_types=1);

namespace App\Modules\Events\Models;

use App\Modules\Events\Support\JsonObject;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only history of a service request's requirements (spec § 6.1). The
 * model refuses updates; PostgreSQL refuses them with a trigger too.
 *
 * @property string $id
 * @property string $service_request_id
 * @property int $version
 * @property array<string, mixed> $answers
 * @property string $notes
 * @property int $schema_version
 * @property string $changed_by_type
 * @property string|null $changed_by_id
 * @property string $changed_by_name
 * @property string|null $reason
 * @property bool $material
 * @property Carbon|null $created_at
 */
class RequirementRevision extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'requirement_revisions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'answers' => JsonObject::class,
            'schema_version' => 'integer',
            'material' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Requirement revisions are append-only.');
        });
    }
}
