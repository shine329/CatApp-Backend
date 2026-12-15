<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Public;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Files\Models\Attachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * `GET /api/v1/public/files/{id}` (spec § 3.4, decision 6): signed-out access
 * to content and partner-portfolio images. Redirects to a short-lived signed
 * URL only when the attachment is an image with visibility `shared` and
 * purpose `content_image` or `partner_portfolio`; anything else is 404, the
 * same as an unknown id.
 */
final class PublicFileController
{
    public function show(string $id): RedirectResponse
    {
        $attachment = Attachment::query()
            ->whereKey(strtoupper($id))
            ->where('visibility', 'shared')
            ->whereIn('purpose', PublicImage::PURPOSES)
            ->first();

        if ($attachment === null || ! $attachment->isImage()) {
            abort(404, 'Not found.');
        }

        /** @var int $minutes */
        $minutes = config('catapp.uploads.signed_url_minutes');
        $url = Storage::disk($attachment->disk)->temporaryUrl($attachment->path, Carbon::now()->addMinutes($minutes));

        // Cacheable for less time than the signed URL lives, so a cached
        // redirect never points to an expired URL.
        $maxAge = max(0, $minutes * 60 - 60);

        return new RedirectResponse($url, 302, ['Cache-Control' => "public, max-age={$maxAge}"]);
    }
}
