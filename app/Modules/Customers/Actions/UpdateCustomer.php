<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Queries\DuplicateCustomers;
use App\Modules\Customers\Support\ContactRedaction;
use App\Modules\Customers\Support\CustomerFields;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\StaleVersionException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff edit (`PATCH /admin/customers/{id}`, mock `updateCustomer`, M1 spec § 4.3).
 * Any of `name, phone, email, city, preferences, status, leadSource, addresses`.
 * Merged → 409; status only `lead|active|inactive`; a phone used by another
 * live customer → 409. Only changed keys are written and audited (contact
 * values masked in the audit). Changing the phone keeps the app link.
 */
final class UpdateCustomer
{
    public const MERGED = 'This record was merged into another customer.';

    private const FIELDS = ['name', 'phone', 'email', 'city', 'preferences', 'status', 'leadSource', 'addresses'];

    public function __construct(private readonly DuplicateCustomers $duplicates) {}

    /** @param array<array-key, mixed> $input */
    public function __invoke(Customer $customer, array $input, ?int $expectedVersion, User $actor): Customer
    {
        if ($customer->isMerged()) {
            throw ErrorResponse::conflict(self::MERGED);
        }

        $fields = CustomerFields::validate($input, self::FIELDS, partial: true);

        try {
            return DB::transaction(function () use ($customer, $fields, $expectedVersion, $actor): Customer {
                /** @var Customer $c */
                $c = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                if ($expectedVersion !== null && $expectedVersion !== $c->version) {
                    throw new StaleVersionException($c->version);
                }
                if ($c->isMerged()) {
                    throw ErrorResponse::conflict(self::MERGED);
                }

                $before = [];
                $after = [];

                if (isset($fields['phone']) && $fields['phone'] !== $c->phone_e164) {
                    $this->duplicates->assertPhoneFree($fields['phone'], $actor, $c->id);
                    $before['phone'] = ContactRedaction::phone($c->phone_e164);
                    $after['phone'] = ContactRedaction::phone($fields['phone']);
                    $c->setPhone($fields['phone']);
                }
                if (array_key_exists('email', $fields) && $fields['email'] !== $c->email) {
                    $before['email'] = ContactRedaction::email($c->email);
                    $after['email'] = ContactRedaction::email($fields['email']);
                    $c->setEmail($fields['email']);
                }
                foreach (['name' => 'name', 'city' => 'city', 'preferences' => 'preferences'] as $key => $column) {
                    if (array_key_exists($key, $fields) && $fields[$key] !== $c->getAttribute($column)) {
                        $before[$key] = $c->getAttribute($column);
                        $after[$key] = $fields[$key];
                        $c->setAttribute($column, $fields[$key]);
                    }
                }
                if (isset($fields['status']) && $fields['status'] !== $c->status) {
                    $before['status'] = $c->status->value;
                    $after['status'] = $fields['status']->value;
                    $c->status = $fields['status'];
                }
                if (isset($fields['leadSource']) && $fields['leadSource'] !== $c->lead_source) {
                    $before['leadSource'] = $c->lead_source->value;
                    $after['leadSource'] = $fields['leadSource']->value;
                    $c->lead_source = $fields['leadSource'];
                }

                if (array_key_exists('addresses', $fields)) {
                    $change = SyncCustomerAddresses::apply($c, $fields['addresses']);
                    if ($change !== null) {
                        [$before['addresses'], $after['addresses']] = $change;
                        // Address rows live in their own table; bump the customer's version too.
                        $c->setUpdatedAt($c->freshTimestamp());
                    }
                }

                if ($after === []) {
                    return $c;
                }

                $c->save();
                Audit::record('customer.updated', $c, before: $before, after: $after, entityLabel: $c->reference);

                return $c;
            });
        } catch (UniqueConstraintViolationException) {
            throw ErrorResponse::conflict(DuplicateCustomers::GENERIC_PHONE_DUPLICATE, ['phone' => ['Duplicate']]);
        }
    }
}
