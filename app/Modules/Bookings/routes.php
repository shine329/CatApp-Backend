<?php

declare(strict_types=1);

/*
 * Bookings (M3 spec § 4–5). One file per surface so the M3 packages never
 * edit the same file: staff `/admin` (WP0 reads, WP-A actions), partner
 * `/partner` (WP-B) and customer `/app` (WP-C). Paths are under /api/v1;
 * record visibility (404 "Booking not found.") is enforced by
 * `BookingAccess`, the middleware checks the permission half.
 */

require __DIR__.'/routes/admin.php';
require __DIR__.'/routes/partner.php';
require __DIR__.'/routes/app.php';
