<?php

declare(strict_types=1);

namespace App\Modules\Files\Http;

use App\Modules\Files\Actions\StoreUpload;
use App\Modules\Files\Domain\LinkedFileAccess;
use App\Modules\Files\Models\Attachment;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * `POST /{surface}/uploads` and `GET /{surface}/files/{id}` for the app, admin
 * and partner surfaces, plus `POST /public/uploads` for partner registration.
 */
final class FileController
{
    public function store(Request $request, StoreUpload $store): JsonResponse
    {
        $surface = self::surface($request);

        $input = $request->validate([
            'file' => ['required', 'file'],
            'purpose' => ['required', 'string', 'max:48'],
            'visibility' => ['sometimes', 'nullable', Rule::in(Attachment::VISIBILITIES)],
        ]);

        /** @var UploadedFile $file */
        $file = $input['file'];
        $owner = $request->user();

        $attachment = $store($surface, $file, $input['purpose'], $input['visibility'] ?? null, $owner instanceof Model ? $owner : null);

        return ApiResponse::created(new AttachmentResource($attachment, $surface));
    }

    /**
     * Redirects to a short-lived signed URL. Customers and partner users can
     * read files they uploaded, plus files another
     * module grants through `LinkedFileAccess` (M1: event attachments); staff can read any file. Files that
     * are not visible return 404, as the status table requires.
     */
    public function show(Request $request, string $id): RedirectResponse
    {
        $surface = self::surface($request);
        $attachment = Attachment::query()->find($id);
        $user = $request->user();

        $visible = $attachment !== null && $user instanceof Model && match ($surface) {
            'admin' => true,
            default => ($attachment->owner_type === $user->getMorphClass() && $attachment->owner_id === (string) $user->getKey())
                || (app()->bound(LinkedFileAccess::class) && app(LinkedFileAccess::class)->canRead($user, $attachment)),
        };

        if (! $visible) {
            abort(404, 'Not found.');
        }

        /** @var int $minutes */
        $minutes = config('catapp.uploads.signed_url_minutes');
        $options = $attachment->isImage() ? [] : [
            'ResponseContentDisposition' => 'attachment; filename="'.addcslashes($attachment->original_name, '"\\').'"',
        ];

        $url = Storage::disk($attachment->disk)->temporaryUrl($attachment->path, Carbon::now()->addMinutes($minutes), $options);

        return new RedirectResponse($url, 302, ['Cache-Control' => 'no-store']);
    }

    private static function surface(Request $request): string
    {
        $surface = $request->route()?->defaults['surface'] ?? null;
        abort_unless(is_string($surface), 500);

        return $surface;
    }
}
