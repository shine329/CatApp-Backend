<?php

declare(strict_types=1);

namespace App\Modules\Files\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Stores an upload in the private bucket (design § 8):
 *   - the purpose decides which surfaces may upload and which visibilities are
 *     allowed (`catapp.uploads.purposes`); the first is the default;
 *   - extension allow-list, size limit, and the sniffed content type must match
 *     the extension (same rule as the console mock's `makeAttachment`);
 *   - files are never public; they are read through short-lived signed URLs.
 */
final class StoreUpload
{
    /**
     * @param  string  $surface  app | admin | partner | public
     */
    public function __invoke(string $surface, UploadedFile $file, string $purpose, ?string $visibility, ?Model $owner): Attachment
    {
        /** @var array<string, string> $aliases */
        $aliases = config('catapp.uploads.purpose_aliases', []);
        $purpose = $aliases[$purpose] ?? $purpose;

        /** @var array<string, array<string, list<string>>> $purposes */
        $purposes = config('catapp.uploads.purposes');
        $allowed = $purposes[$purpose][$surface] ?? null;
        if ($allowed === null) {
            throw ValidationException::withMessages(['purpose' => ['This purpose is not allowed here.']]);
        }

        $visibility ??= $allowed[0];
        if (! in_array($visibility, $allowed, true)) {
            throw ValidationException::withMessages(['visibility' => ['Allowed: '.implode(', ', $allowed).'.']]);
        }

        /** @var array<string, list<string>> $types */
        $types = config('catapp.uploads.types');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! array_key_exists($ext, $types)) {
            throw ValidationException::withMessages(['file' => [".{$ext} files are not allowed. Allowed: ".implode(', ', array_keys($types)).'.']]);
        }

        /** @var int $maxMb */
        $maxMb = config('catapp.uploads.max_size_mb');
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => ["Files must be under {$maxMb} MB."]]);
        }

        // Read the bytes ourselves; never trust the client's Content-Type.
        $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file->getRealPath());
        if (! in_array($sniffed, $types[$ext], true)) {
            throw ValidationException::withMessages(['file' => ['The file content does not match its extension.']]);
        }

        /** @var string $disk */
        $disk = config('catapp.uploads.disk');
        $id = (string) Str::ulid();
        $dir = $purpose.'/'.Carbon::now()->format('Y/m');
        $path = Storage::disk($disk)->putFileAs($dir, $file, $id.'.'.$ext, ['visibility' => 'private']);
        if ($path === false) {
            throw new HttpException(503, 'File storage is unavailable. Try again shortly.');
        }

        $attachment = new Attachment([
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner?->getKey(),
            'uploaded_by_label' => $owner instanceof User ? $owner->name : ($owner !== null ? 'Customer' : 'Public'),
            'purpose' => $purpose,
            'visibility' => $visibility,
            'disk' => $disk,
            'path' => $path,
            'original_name' => self::safeName($file->getClientOriginalName()),
            'mime_type' => $sniffed,
            'size_bytes' => $size,
            'sha256' => (string) hash_file('sha256', (string) $file->getRealPath()),
        ]);
        $attachment->id = $id;
        $attachment->save();

        Audit::record('file.uploaded', $attachment, after: ['purpose' => $purpose, 'visibility' => $visibility, 'sizeBytes' => $size], entityLabel: $attachment->original_name);

        return $attachment;
    }

    private static function safeName(string $name): string
    {
        $clean = preg_replace('/[^\w.\- ]+/u', '_', $name) ?? 'file';

        return mb_substr($clean, 0, 200);
    }
}
