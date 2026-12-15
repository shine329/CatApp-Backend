<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Support;

use App\Modules\Customers\Domain\CustomerStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer side effects of event writes (spec § 6.5 step 7, § 6.6 submit
 * step 4): `last_interaction_at = now`; on submission a `lead` becomes
 * `active` (a status change bumps the customer's version).
 */
final class CustomerTouch
{
    public static function interacted(string $customerId, bool $submitted): void
    {
        $now = Carbon::now();
        DB::table('customers')->where('id', $customerId)->update(['last_interaction_at' => $now]);

        if ($submitted) {
            DB::table('customers')
                ->where('id', $customerId)
                ->where('status', CustomerStatus::Lead->value)
                ->update(['status' => CustomerStatus::Active->value, 'version' => DB::raw('version + 1'), 'updated_at' => $now]);
        }
    }
}
