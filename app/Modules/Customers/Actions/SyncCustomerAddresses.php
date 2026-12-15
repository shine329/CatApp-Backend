<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;

/**
 * Replaces a customer's address list (staff `addresses` extension and app
 * profile). Items whose `id` matches an existing address update it in place;
 * other items are created; addresses not in the list are deleted. Runs inside
 * the caller's transaction.
 *
 * @phpstan-import-type AddressInput from \App\Modules\Customers\Support\CustomerFields
 */
final class SyncCustomerAddresses
{
    /**
     * @param  list<AddressInput>  $addresses
     * @return array{0: list<array<string, string|null>>, 1: list<array<string, string|null>>}|null before/after when something changed
     */
    public static function apply(Customer $customer, array $addresses): ?array
    {
        $existing = CustomerAddress::query()->where('customer_id', $customer->id)->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
        $before = $existing->values()->map(fn (CustomerAddress $a): array => self::snapshot($a))->all();

        $keep = [];
        foreach ($addresses as $i => $a) {
            $row = $a['id'] !== null ? $existing->get($a['id']) : null;
            $row ??= new CustomerAddress(['customer_id' => $customer->id]);
            $row->fill([
                'label' => $a['label'],
                'line1' => $a['line1'],
                'line2' => $a['line2'],
                'city' => $a['city'],
                'state' => $a['state'],
                'postal_code' => $a['postalCode'],
                'sort_order' => $i,
            ]);
            if (! $row->exists || $row->isDirty()) {
                $row->save();
            }
            $keep[] = $row;
        }

        $keepIds = array_map(fn (CustomerAddress $a): string => $a->id, $keep);
        CustomerAddress::query()->where('customer_id', $customer->id)->whereNotIn('id', $keepIds)->delete();

        $after = array_map(fn (CustomerAddress $a): array => self::snapshot($a), $keep);
        $customer->unsetRelation('addresses');

        return $before === $after ? null : [array_values($before), $after];
    }

    /** @return array<string, string|null> */
    private static function snapshot(CustomerAddress $a): array
    {
        return [
            'label' => $a->label,
            'line1' => $a->line1,
            'line2' => $a->line2,
            'city' => $a->city,
            'state' => $a->state,
            'postalCode' => $a->postal_code,
        ];
    }
}
