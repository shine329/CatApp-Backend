<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

/** Staff/partner notification types of the Quotations module (console `NotificationType`, spec § 7.4). */
final class QuotationNotifications
{
    public const PARTNER_RESPONSE = 'partner_response';

    public const QUOTATION_SUBMITTED = 'quotation_submitted';

    public const QUOTATION_APPROVED = 'quotation_approved';

    public const REVISION_REQUESTED = 'revision_requested';

    public const QUOTATION_CLOSED = 'quotation_closed';
}
