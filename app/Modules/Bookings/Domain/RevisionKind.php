<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Domain;

/** `booking_revisions.kind` (spec § 2.2). */
enum RevisionKind: string
{
    case Created = 'created';
    case Status = 'status';
    case Reschedule = 'reschedule';
    case PartnerReplaced = 'partner_replaced';
    case ScopeChange = 'scope_change';
    case Note = 'note';
}
