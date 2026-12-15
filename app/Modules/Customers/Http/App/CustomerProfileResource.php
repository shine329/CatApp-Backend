<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\App;

use App\Modules\Customers\Domain\AppLanguage;
use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Domain\NotificationPreferences;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * App `CustomerProfile` (mobile `user.dart`, M1 spec § 4.4). Allow-list only:
 * no reference, lead source, status, executive or notes. Before the CRM record
 * exists the profile is empty (`fullName ""`), which sends the app to profile
 * setup. `countryCode`/`phone` always come from the sign-in identity.
 */
final class CustomerProfileResource extends JsonResource
{
    public function __construct(private readonly CustomerAccount $account, private readonly ?Customer $customer)
    {
        parent::__construct($account);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        [$countryCode, $phone] = CustomerPhone::split($this->account->phone_e164);
        $c = $this->customer;

        return [
            'userId' => $this->account->id,
            'fullName' => $c->name ?? '',
            'countryCode' => $countryCode,
            'phone' => $phone,
            'email' => $c->email ?? '',
            'language' => $c->language ?? AppLanguage::DEFAULT,
            'city' => $c->city ?? '',
            'photoUrl' => $c?->photo_attachment_id !== null ? "/api/v1/app/files/{$c->photo_attachment_id}" : null,
            'addresses' => $c === null ? [] : $c->addresses->map(fn (CustomerAddress $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'line1' => $a->line1,
                'line2' => $a->line2 ?? '',
                'city' => $a->city,
                'state' => $a->state,
                'postalCode' => $a->postal_code ?? '',
            ])->values()->all(),
            'notificationPreferences' => NotificationPreferences::resolve($c?->app_notification_preferences),
            'deletionRequestedAt' => $c?->deletion_requested_at?->toIso8601ZuluString(),
        ];
    }
}
