<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Support\PublicCatalogCache;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/catalog/forms/{key}/publish` (spec § 2.4, mock `publishForm`).
 * In one transaction: the current published version → archived, the draft →
 * published (published_at, published_by). Audit catalog.form_published.
 */
final class PublishForm
{
    public function __invoke(string $key, User $actor): FormSchema
    {
        return DB::transaction(function () use ($key, $actor): FormSchema {
            $rows = FormSchema::query()->where('schema_key', $key)->lockForUpdate()->get();

            $draft = $rows->first(fn (FormSchema $f): bool => $f->status === FormSchemaStatus::Draft);
            if ($draft === null) {
                throw new HttpException(409, 'There is no draft to publish.');
            }

            $activeCount = count($draft->activeFields());
            if ($activeCount === 0) {
                throw ValidationException::withMessages(['fields' => ['Add at least one active field.']]);
            }

            foreach ($rows as $row) {
                if ($row->status === FormSchemaStatus::Published) {
                    $row->status = FormSchemaStatus::Archived;
                    $row->save();
                }
            }

            $draft->fill([
                'status' => FormSchemaStatus::Published,
                'published_at' => Carbon::now(),
                'published_by_id' => $actor->id,
                'published_by_name' => $actor->name,
            ])->save();

            Audit::record('catalog.form_published', $draft, after: ['version' => $draft->version, 'fields' => count($draft->fields)], entityLabel: $draft->label());
            PublicCatalogCache::flushAfterCommit();

            return $draft;
        });
    }
}
