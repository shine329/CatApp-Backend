<?php

declare(strict_types=1);

namespace App\Modules\Comms\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;

/** Who writes a message, and which login owns the files they attach. */
final class Sender
{
    private function __construct(
        /** @var 'staff'|'customer'|'partner' */
        public readonly string $kind,
        public readonly string $id,
        public readonly string $name,
        public readonly string $ownerType,
        public readonly string $ownerId,
    ) {}

    public static function user(User $user): self
    {
        return new self($user->isPartnerUser() ? 'partner' : 'staff', $user->id, $user->name, $user->getMorphClass(), $user->id);
    }

    public static function customer(Customer $customer, CustomerAccount $account): self
    {
        return new self('customer', $customer->id, $customer->name !== '' ? $customer->name : 'Customer', $account->getMorphClass(), $account->id);
    }

    public function isStaff(): bool
    {
        return $this->kind === 'staff';
    }
}
