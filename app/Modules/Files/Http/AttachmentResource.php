<?php

declare(strict_types=1);

namespace App\Modules\Files\Http;

use App\Modules\Files\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console/app `Attachment` (catapp-admin core/models/common.ts). `url` is the
 * API path that redirects to a 5-minute signed URL, never a bucket URL.
 *
 * @property Attachment $resource
 */
final class AttachmentResource extends JsonResource
{
    public function __construct(Attachment $resource, private readonly string $surface)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $a = $this->resource;
        $filesSurface = $this->surface === 'public' ? null : $this->surface;

        return [
            'id' => $a->id,
            'name' => $a->original_name,
            'mimeType' => $a->mime_type,
            'sizeBytes' => $a->size_bytes,
            'url' => $filesSurface !== null ? "/api/v1/{$filesSurface}/files/{$a->id}" : null,
            'kind' => $a->isImage() ? 'image' : 'document',
            'purpose' => $a->purpose,
            'visibility' => $a->visibility,
            'uploadedAt' => $a->created_at?->toIso8601ZuluString(),
            'uploadedBy' => $a->uploaded_by_label,
        ];
    }
}
