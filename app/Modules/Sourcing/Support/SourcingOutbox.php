<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

/**
 * Outbox notification types written by the Sourcing module (console
 * `NotificationType`, M2 spec § 7.4). Rows go through the M1
 * `Events\Support\Outbox` writer.
 */
final class SourcingOutbox
{
    public const QUOTATION_REQUEST = 'quotation_request';

    public const PARTNER_RESPONSE = 'partner_response';
}
