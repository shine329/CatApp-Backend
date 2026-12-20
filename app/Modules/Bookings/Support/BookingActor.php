<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Identity\Models\User;

/**
 * Who changes a booking — the "actor-ish" triple Proposals passes around
 * (`kind`, `id`, `name`) plus the signed-in staff/partner `User` when there
 * is one (audit actor; outbox skips the acting user).
 *
 *   - `kind`: `staff` | `partner` | `customer` | `system` (revision `by_kind`, activity `actor_kind`);
 *   - `id`: user id (staff/partner), CRM customer id (customer) or null (system);
 *   - `name`: display name written to revisions and activity.
 */
final class BookingActor
{
    public const SYSTEM_NAME = ActivityActor::SYSTEM_NAME;

    private function __construct(
        public readonly string $kind,
        public readonly ?string $id,
        public readonly string $name,
        public readonly ?User $user = null,
    ) {}

    /** A console user, or a partner user (kind `partner`) acting in the partner workspace. */
    public static function staff(User $user): self
    {
        return new self($user->isPartnerUser() ? 'partner' : 'staff', $user->id, $user->name, $user);
    }

    /** Alias of `staff()` for readability in partner actions. */
    public static function partner(User $user): self
    {
        return self::staff($user);
    }

    /** The customer acting in the app (`id` = CRM customer id). */
    public static function customer(Customer $customer, ?string $name = null): self
    {
        return new self('customer', $customer->id, $name ?? ($customer->name !== '' ? $customer->name : 'Customer'));
    }

    /**
     * A customer action recorded by staff ("{customer} via {staff}", as
     * staff-recorded proposal decisions are written). `user` is the staff
     * member, so audit and outbox see them.
     */
    public static function customerVia(Customer $customer, User $staff): self
    {
        $name = $customer->name !== '' ? $customer->name : 'Customer';

        return new self('customer', $customer->id, "{$name} via {$staff->name}", $staff);
    }

    public static function system(?string $name = null): self
    {
        return new self('system', null, $name ?? self::SYSTEM_NAME);
    }

    /** Any explicit triple (e.g. a decision's stored actor during the backfill). */
    public static function of(string $kind, ?string $id, string $name, ?User $user = null): self
    {
        return new self(in_array($kind, ['staff', 'partner', 'customer', 'system'], true) ? $kind : 'system', $id, $name, $user);
    }

    public function isPartner(): bool
    {
        return $this->kind === 'partner';
    }
}
