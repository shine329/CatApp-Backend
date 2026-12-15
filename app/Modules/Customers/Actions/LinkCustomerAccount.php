<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;

/**
 * Links the mobile sign-in identity to its CRM record (M1 spec § 4.2 step 1,
 * design § 6.1). Called after OTP verification and before any `/app` use of
 * the profile: when no customer has `account_id = account.id`, the live,
 * unlinked customer with the same phone hash is linked. Audit
 * `customer.account_linked` (actor: the customer).
 *
 * Returns the linked customer, or null when there is none yet.
 */
final class LinkCustomerAccount
{
    public function __invoke(CustomerAccount $account): ?Customer
    {
        $linked = Customer::query()->where('account_id', $account->id)->first();
        if ($linked !== null) {
            return $linked;
        }

        return DB::transaction(function () use ($account): ?Customer {
            $candidate = Customer::query()
                ->where('phone_hash', $account->phone_hash)
                ->where('status', '<>', CustomerStatus::Merged->value)
                ->whereNull('account_id')
                ->lockForUpdate()
                ->first();

            if ($candidate === null) {
                return null;
            }

            $candidate->account_id = $account->id;
            $candidate->save();

            Audit::record(
                'customer.account_linked',
                $candidate,
                after: ['accountId' => $account->id],
                actor: $account,
                entityLabel: $candidate->reference,
            );

            return $candidate;
        });
    }
}
