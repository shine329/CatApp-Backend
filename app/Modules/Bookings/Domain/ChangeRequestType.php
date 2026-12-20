<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Domain;

/** A customer's booking change request type (spec § 2.3, § 5). */
enum ChangeRequestType: string
{
    case Modification = 'modification';
    case Cancellation = 'cancellation';
}
