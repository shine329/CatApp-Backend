<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Domain;

/** `pricing_decisions.status` (M2 spec § 1.2). One `active` and at most one `pending_approval` per quotation. */
enum PricingStatus: string
{
    case Active = 'active';
    case PendingApproval = 'pending_approval';
    case Rejected = 'rejected';
    case Replaced = 'replaced';
}
