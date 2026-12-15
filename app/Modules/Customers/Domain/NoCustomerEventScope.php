<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Default `CustomerEventScope` until the Events module rebinds it: no customer is reachable through events. */
final class NoCustomerEventScope implements CustomerEventScope
{
    public function customerIdsWithVisibleEvents(User $user): Builder
    {
        return DB::table('customers')->select('customers.id')->whereRaw('1 = 0');
    }
}
