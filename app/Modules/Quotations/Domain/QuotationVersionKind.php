<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Domain;

/** `quotation_versions.kind` (M2 spec § 1.2). */
enum QuotationVersionKind: string
{
    case PartnerSubmission = 'partner_submission';
    case PartnerRevision = 'partner_revision';
    case Negotiated = 'negotiated';
}
