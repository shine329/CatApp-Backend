<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Domain\FormFieldDefinitions;
use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Support\PublicCatalogCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `PUT /admin/catalog/forms/{key}/draft` (spec § 2.4, mock `saveFormDraft`).
 *
 * Validates the fields (FormFieldDefinitions). If the key has a draft, its
 * title and fields are replaced (audit catalog.form_draft_saved); otherwise a
 * new draft is created with version = highest version + 1 (audit
 * catalog.form_draft_created). Published versions never change, so answers
 * stored against them stay readable.
 *
 * `If-Unmodified-Since-Version`, when sent, must equal the version number of
 * the draft being replaced.
 */
final class SaveFormDraft
{
    public function __invoke(string $key, ?string $title, mixed $fields, ?int $expectedVersion = null): FormSchema
    {
        $fields = FormFieldDefinitions::normalize($fields);
        $title = CatalogInput::text($title);

        try {
            return DB::transaction(function () use ($key, $title, $fields, $expectedVersion): FormSchema {
                // Lock every version of the key: serialises drafts and publishing.
                $rows = FormSchema::query()->where('schema_key', $key)->orderByDesc('version')->lockForUpdate()->get();
                $draft = $rows->first(fn (FormSchema $f): bool => $f->status === FormSchemaStatus::Draft);

                if ($draft !== null) {
                    ExpectedVersion::assert($expectedVersion, $draft->version);
                    $before = ['title' => $draft->title, 'fields' => array_column($draft->fields, 'id')];
                    $draft->fill(['title' => $title, 'fields' => $fields])->save();
                    Audit::record('catalog.form_draft_saved', $draft, before: $before, after: self::summary($draft), entityLabel: $draft->label());
                } else {
                    $draft = FormSchema::query()->create([
                        'schema_key' => $key,
                        'version' => ((int) $rows->max('version')) + 1,
                        'status' => FormSchemaStatus::Draft,
                        'title' => $title,
                        'fields' => $fields,
                    ]);
                    Audit::record('catalog.form_draft_created', $draft, after: self::summary($draft), entityLabel: $draft->label());
                }

                PublicCatalogCache::flushAfterCommit();

                return $draft;
            });
        } catch (UniqueConstraintViolationException) {
            // Two first drafts of a new key at the same moment.
            throw new HttpException(409, 'This form was changed by someone else. Reload it and try again.');
        }
    }

    /** @return array{title: string|null, fields: list<mixed>} */
    private static function summary(FormSchema $f): array
    {
        return ['title' => $f->title, 'fields' => array_column($f->fields, 'id')];
    }
}
