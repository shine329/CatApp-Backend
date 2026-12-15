<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Queries\DuplicateCustomers;
use App\Modules\Customers\Support\CustomerFields;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Customers\Support\StaffDirectory;
use App\Modules\Identity\Models\User;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff create (`POST /admin/customers`, mock `createCustomer`, M1 spec § 4.3):
 *
 *   1. field rules → 422 "Please correct the highlighted fields.";
 *      `assignedExecutiveId` must be an active internal user → 422;
 *   2. same phone on a live customer → 409 `errors.phone ["Duplicate"]`, always
 *      (the record is named only when the caller can see it, decision 8);
 *   3. possible duplicates by email or name, unless `force` → 409 `errors.duplicate [ids]`;
 *   4. insert as `lead`, audit `customer.created`.
 *
 * Also used by the Events module for `newCustomer` on staff "create on behalf".
 */
final class CreateCustomer
{
    public function __construct(private readonly DuplicateCustomers $duplicates) {}

    /**
     * @param  array<array-key, mixed>  $input  name, phone, email?, city, leadSource, preferences?, assignedExecutiveId?, force?
     */
    public function __invoke(array $input, User $actor): Customer
    {
        $fields = CustomerFields::validateNew($input, withPreferences: true);

        $executive = null;
        $executiveId = $input['assignedExecutiveId'] ?? null;
        if ($executiveId !== null && $executiveId !== '') {
            $executive = StaffDirectory::requireActiveInternal($executiveId, 'assignedExecutiveId');
        }

        $phone = $fields['phone'];
        $this->duplicates->assertPhoneFree($phone, $actor);

        if (! filter_var($input['force'] ?? false, FILTER_VALIDATE_BOOL)) {
            $possible = $this->duplicates->visibleMatches($actor, name: $fields['name'], email: $fields['email']);
            if ($possible->isNotEmpty()) {
                $list = $possible->map(fn (Customer $c): string => "{$c->name} ({$c->reference})")->implode(', ');

                throw ErrorResponse::conflict(
                    "Possible duplicate: {$list}. Confirm to create anyway.",
                    ['duplicate' => array_values($possible->map(fn (Customer $c): string => $c->id)->all())],
                );
            }
        }

        try {
            return DB::transaction(function () use ($fields, $phone, $executive, $actor): Customer {
                $customer = new Customer;
                $customer->reference = ReferenceNumbers::next('CUS');
                $customer->name = $fields['name'];
                $customer->setPhone($phone);
                $customer->setEmail($fields['email']);
                $customer->city = $fields['city'];
                $customer->lead_source = $fields['leadSource'];
                $customer->status = CustomerStatus::Lead;
                $customer->preferences = $fields['preferences'] ?? [];
                $customer->assigned_executive_id = $executive?->id;
                $customer->created_by_id = $actor->id;
                $customer->last_interaction_at = Carbon::now();
                $customer->save();

                Audit::record(
                    'customer.created',
                    $customer,
                    after: ['name' => $customer->name, 'leadSource' => $customer->lead_source->value],
                    entityLabel: $customer->reference,
                );

                return $customer;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent create took the phone between the check and the insert.
            throw ErrorResponse::conflict(DuplicateCustomers::GENERIC_PHONE_DUPLICATE, ['phone' => ['Duplicate']]);
        }
    }
}
