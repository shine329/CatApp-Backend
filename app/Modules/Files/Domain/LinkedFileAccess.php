<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain;

use App\Modules\Files\Models\Attachment;
use Illuminate\Database\Eloquent\Model;

/**
 * Port for modules that link files to records a non-staff user may see
 * (M1 spec § 6.8: customers read attachments linked to their own events
 * with visibility `customer|shared`). Implementations are bound by the
 * owning module; with none bound, only the uploader can read the file.
 */
interface LinkedFileAccess
{
    public function canRead(Model $user, Attachment $attachment): bool;
}
