<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lazy creation of the CRM record for an app user (M1 spec § 4.2 step 2), used
 * by `PUT /app/me` and the Events module's `POST /app/events`. Links an
 * existing record by phone hash first; otherwise creates
 * `{name, phone from the account, city, lead_source mobile_app, status lead, created_by null}`
 * and audits `customer.created` (actor: the customer).
 *
 * Must run inside the caller's transaction or on its own; it serialises on the
 * account row so concurrent first requests create one record.
 */
final class EnsureCustomerForAccount
{
    public const PHONE_TAKEN = 'Your profile could not be set up because this number is already linked to another account. Contact CatApp support.';

    public function __construct(private readonly LinkCustomerAccount $link) {}

    public function __invoke(CustomerAccount $account, string $name = '', string $city = ''): Customer
    {
        return DB::transaction(function () use ($account, $name, $city): Customer {
            CustomerAccount::query()->whereKey($account->id)->lockForUpdate()->first();

            $customer = ($this->link)($account);
            if ($customer !== null) {
                return $customer;
            }

            // A live record with this phone that belongs to another account (staff changed its phone).
            $taken = Customer::query()
                ->where('phone_hash', $account->phone_hash)
                ->where('status', '<>', CustomerStatus::Merged->value)
                ->exists();
            if ($taken) {
                throw new HttpException(409, self::PHONE_TAKEN);
            }

            $customer = new Customer;
            $customer->reference = ReferenceNumbers::next('CUS');
            $customer->account_id = $account->id;
            $customer->name = mb_substr(trim($name), 0, 120);
            $customer->setPhone($account->phone_e164);
            $customer->city = mb_substr(trim($city), 0, 120);
            $customer->lead_source = LeadSource::MobileApp;
            $customer->status = CustomerStatus::Lead;
            $customer->created_by_id = null;
            $customer->last_interaction_at = Carbon::now();
            $customer->save();

            Audit::record(
                'customer.created',
                $customer,
                after: ['name' => $customer->name, 'leadSource' => LeadSource::MobileApp->value],
                actor: $account,
                entityLabel: $customer->reference,
            );

            return $customer;
        });
    }
}
