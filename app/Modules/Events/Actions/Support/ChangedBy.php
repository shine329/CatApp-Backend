<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;

/** Author of a requirement revision: `staff|customer|system` (spec § 6.1). */
final class ChangedBy
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly string $name,
    ) {}

    public static function staff(User $user): self
    {
        return new self('staff', $user->id, $user->name);
    }

    public static function customer(Customer $customer): self
    {
        return new self('customer', $customer->id, $customer->name !== '' ? $customer->name : 'Customer');
    }
}
