<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Domain\ImmutableFormSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One version of a dynamic form (spec § 2.1). The API `id` is `schema_key`;
 * `version` is the form version (1, 2, …), not an optimistic-lock counter.
 *
 * Published and archived rows are immutable: the PostgreSQL trigger
 * `form_schemas_immutable` enforces it in the database and the model events
 * below enforce it for every driver. The only allowed change to such a row is
 * `status` published → archived.
 *
 * @property string $id
 * @property string $schema_key
 * @property int $version
 * @property FormSchemaStatus $status
 * @property string|null $title
 * @property list<array<string, mixed>> $fields
 * @property Carbon|null $published_at
 * @property string|null $published_by_id
 * @property string|null $published_by_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FormSchema extends Model
{
    use HasUlids;

    protected $table = 'form_schemas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'status' => FormSchemaStatus::class,
            'fields' => 'array',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (FormSchema $schema): void {
            $from = FormSchemaStatus::from((string) $schema->getRawOriginal('status'));
            if ($from === FormSchemaStatus::Draft) {
                return;
            }

            $changed = array_diff(array_keys($schema->getDirty()), ['status', 'updated_at']);
            $to = $schema->status;
            $statusOk = $to === $from || ($from === FormSchemaStatus::Published && $to === FormSchemaStatus::Archived);

            if ($changed !== [] || ! $statusOk) {
                throw new ImmutableFormSchema("Form {$schema->schema_key} v{$schema->version} is {$from->value} and cannot change.");
            }
        });

        static::deleting(function (FormSchema $schema): void {
            if ((string) $schema->getRawOriginal('status') !== FormSchemaStatus::Draft->value) {
                throw new ImmutableFormSchema("Form {$schema->schema_key} v{$schema->version} is {$schema->status->value} and cannot be deleted.");
            }
        });
    }

    /** The version clients fill in: the latest published one, if any. */
    public static function latestPublished(string $key): ?self
    {
        return self::query()
            ->where('schema_key', $key)
            ->where('status', FormSchemaStatus::Published->value)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Latest published version of each key that has one.
     *
     * @param  list<string>|null  $keys  null = every key
     * @return array<string, FormSchema> keyed by schema_key
     */
    public static function latestPublishedByKey(?array $keys = null): array
    {
        $rows = self::query()
            ->where('status', FormSchemaStatus::Published->value)
            ->when($keys !== null, fn (Builder $q) => $q->whereIn('schema_key', $keys ?? []))
            ->orderBy('schema_key')
            ->orderByDesc('version')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row->schema_key] ??= $row;
        }

        return $byKey;
    }

    /**
     * Fields with `active` not false: what customers see and what answers are
     * validated against.
     *
     * @return list<array<string, mixed>>
     */
    public function activeFields(): array
    {
        return array_values(array_filter($this->fields, fn (array $f): bool => ($f['active'] ?? true) !== false));
    }

    public function label(): string
    {
        return "{$this->schema_key} v{$this->version}";
    }
}
