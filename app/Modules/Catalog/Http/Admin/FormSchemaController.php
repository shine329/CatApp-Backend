<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Admin;

use App\Modules\Catalog\Actions\PublishForm;
use App\Modules\Catalog\Actions\SaveFormDraft;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Staff form-schema management (spec § 2.4). `{key}` is the schema key, e.g.
 * `catering` or `event_wedding` (decision 5: event question forms are edited
 * here too).
 */
final class FormSchemaController
{
    /** `GET /admin/catalog/forms/{key}/versions` — newest first, every status. */
    public function versions(string $key): JsonResponse
    {
        $rows = FormSchema::query()->where('schema_key', $key)->orderByDesc('version')->get();

        return ApiResponse::data(FormSchemaResource::collection($rows));
    }

    /** `GET /admin/catalog/forms/{key}[?version=n]` — without version: latest published; `data: null` when none. */
    public function show(Request $request, string $key): JsonResponse
    {
        $input = $request->validate(['version' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $version = isset($input['version']) ? (int) $input['version'] : null;

        $schema = $version !== null
            ? FormSchema::query()->where('schema_key', $key)->where('version', $version)->first()
            : FormSchema::latestPublished($key);

        return ApiResponse::data($schema !== null ? new FormSchemaResource($schema) : null);
    }

    /** `PUT /admin/catalog/forms/{key}/draft` */
    public function saveDraft(Request $request, string $key, SaveFormDraft $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);
        $input = $request->validate([
            'id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'fields' => ['present', 'array'],
        ], ['fields.present' => 'Send the fields as a list.', 'fields.array' => 'Send the fields as a list.']);

        if (isset($input['id']) && $input['id'] !== $key) {
            throw ValidationException::withMessages(['id' => ['The form id must match the address.']]);
        }

        $draft = $save($key, $input['title'] ?? null, $request->input('fields'), $expected);

        return ApiResponse::data(new FormSchemaResource($draft));
    }

    /** `POST /admin/catalog/forms/{key}/publish` */
    public function publish(Request $request, string $key, PublishForm $publish): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return ApiResponse::data(new FormSchemaResource($publish($key, $user)));
    }
}
