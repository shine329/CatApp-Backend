<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Carbon;

/**
 * A CRM customer written directly (no API, no audit).
 *
 * @param  array<string, mixed>  $attributes  plain columns, plus `phone` / `email`
 */
function customersMake(array $attributes = []): Customer
{
    $phone = $attributes['phone'] ?? '+91'.random_int(6000000000, 9999999999);
    $email = $attributes['email'] ?? null;
    unset($attributes['phone'], $attributes['email']);

    $c = new Customer;
    $c->reference = ReferenceNumbers::next('CUS');
    $c->name = 'Customer '.substr($phone, -4);
    $c->city = 'Kochi';
    $c->lead_source = LeadSource::Phone;
    $c->status = CustomerStatus::Lead;
    $c->last_interaction_at = Carbon::now();
    $c->setPhone($phone);
    $c->setEmail($email);
    $c->forceFill($attributes);
    $c->save();

    return $c;
}

/**
 * A staff user holding exactly the given permissions (no role).
 *
 * @param  list<string>  $permissions
 */
function customersStaffWith(array $permissions): User
{
    $user = staffUser([]);
    $user->syncExtraPermissions($permissions);

    return $user;
}
