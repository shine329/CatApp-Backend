<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;

/** Who wrote an activity entry (spec § 1.7): kind `staff|partner|customer|system`, id and display name. */
final class ActivityActor
{
    public const SYSTEM_NAME = 'CatApp system';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $id,
        public readonly string $name,
    ) {}

    public static function staff(User $user): self
    {
        return new self($user->isPartnerUser() ? 'partner' : 'staff', $user->id, $user->name);
    }

    /** A customer acting in the app; `id` is the CRM customer id (the app shows "You" for it). */
    public static function customer(Customer $customer): self
    {
        return new self('customer', $customer->id, $customer->name !== '' ? $customer->name : 'Customer');
    }

    public static function system(): self
    {
        return new self('system', null, self::SYSTEM_NAME);
    }
}
