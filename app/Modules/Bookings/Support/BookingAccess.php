<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Bookings\Models\Booking;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Record rules for bookings. Missing or out of scope is always
 * `404 "Booking not found."` (never 403; the event is not revealed).
 *
 *   - staff: the booking's event must be visible (`canSeeEvent`, M1 § 1.6);
 *   - partner: the booking belongs to the user's partner (mock `requirePartner`);
 *   - customer: the booking's event belongs to the customer. Event access in
 *     the app is owner-only today, so `$ownerOnly` changes nothing yet; it
 *     marks the endpoints (change requests, reviews) that must stay
 *     owner-only once shared event access exists.
 *
 * Pass `$lock = true` inside a transaction to `SELECT … FOR UPDATE`.
 */
final class BookingAccess
{
    public static function forStaff(User $user, string $id, bool $lock = false): Booking
    {
        $booking = self::find($id, $lock);
        $event = $booking !== null ? Event::query()->find($booking->event_id) : null;
        if ($booking === null || $event === null || $user->isPartnerUser() || ! app(EventVisibility::class)->canSee($user, $event)) {
            throw self::notFound();
        }

        return $booking;
    }

    public static function forPartner(User $user, string $id, bool $lock = false): Booking
    {
        $booking = self::find($id, $lock);
        if ($booking === null || $user->partner_id === null || $booking->partner_id !== $user->partner_id) {
            throw self::notFound();
        }

        return $booking;
    }

    public static function forCustomer(Customer $customer, string $id, bool $ownerOnly, bool $lock = false): Booking
    {
        $booking = self::find($id, $lock);
        $ownsEvent = $booking !== null && Event::query()->whereKey($booking->event_id)->where('customer_id', $customer->id)->where('is_draft', false)->exists();
        if ($booking === null || ! $ownsEvent) {
            throw self::notFound();
        }

        return $booking;
    }

    public static function notFound(): HttpException
    {
        return new HttpException(404, Booking::NOT_FOUND);
    }

    private static function find(string $id, bool $lock): ?Booking
    {
        if (strlen($id) !== 26) {
            return null;
        }

        return Booking::query()
            ->whereKey(strtolower($id))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }
}
