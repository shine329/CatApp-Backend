<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Domain;

/**
 * Who wrote a review (spec § 2.4): the customer in the app, or staff
 * recording feedback. A customer review replaces a staff one.
 */
enum ReviewSource: string
{
    case Customer = 'customer';
    case Staff = 'staff';
}
