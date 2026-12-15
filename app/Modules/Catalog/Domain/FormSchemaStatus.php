<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/** `form_schemas.status` (spec § 10). */
enum FormSchemaStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
