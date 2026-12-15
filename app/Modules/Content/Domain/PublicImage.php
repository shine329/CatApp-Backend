<?php

declare(strict_types=1);

namespace App\Modules\Content\Domain;

use App\Modules\Files\Models\Attachment;
use Illuminate\Validation\ValidationException;

/**
 * Images shown to signed-out customers (spec § 3.4, decision 6).
 *
 * Uploads live in a private bucket. An attachment with visibility `shared`
 * and purpose `content_image` or `partner_portfolio` is served publicly by
 * `GET /api/v1/public/files/{id}`, which redirects to a 5-minute signed URL.
 *
 * Content writes accept either an absolute `https://` URL (stock images) or a
 * reference to such an upload: the `url` the upload returned
 * (`/api/v1/admin/files/{id}`), the public route itself, or an absolute URL
 * ending in either path. Uploads are stored as the public route
 * `/api/v1/public/files/{id}`; responses turn it into an absolute URL.
 */
final class PublicImage
{
    public const PURPOSES = ['content_image', 'partner_portfolio'];

    public const ROUTE_PREFIX = '/api/v1/public/files/';

    private const UPLOAD_PATH = '#^(?:https?://[^/]+)?/api/v1/(?:admin|partner|public)/files/([0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26})$#';

    public static function route(string $attachmentId): string
    {
        return self::ROUTE_PREFIX.$attachmentId;
    }

    /**
     * Normalises an image reference for storage. Blank → ''.
     *
     * @param  string  $field  error key
     * @param  list<string>  $purposes  upload purposes accepted for this field
     *
     * @throws ValidationException
     */
    public static function normalize(?string $value, string $field, array $purposes = ['content_image']): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 2048) {
            throw ValidationException::withMessages([$field => ['Image addresses must be under 2048 characters.']]);
        }

        if (preg_match(self::UPLOAD_PATH, $value, $m) === 1) {
            $id = strtoupper($m[1]);
            $ok = Attachment::query()
                ->whereKey($id)
                ->where('visibility', 'shared')
                ->whereIn('purpose', $purposes)
                ->where('mime_type', 'like', 'image/%')
                ->exists();
            if (! $ok) {
                throw ValidationException::withMessages([$field => ['Upload the image as a shared content image, or use an https:// address.']]);
            }

            return self::route($id);
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        $host = parse_url($value, PHP_URL_HOST);
        if (filter_var($value, FILTER_VALIDATE_URL) === false || $scheme !== 'https' || ! is_string($host) || $host === '') {
            throw ValidationException::withMessages([$field => ['Use an https:// image address or an uploaded image.']]);
        }

        return $value;
    }

    /** Stored value → what clients receive (public route made absolute). */
    public static function present(?string $stored): ?string
    {
        if ($stored !== null && str_starts_with($stored, self::ROUTE_PREFIX)) {
            return url($stored);
        }

        return $stored;
    }
}
