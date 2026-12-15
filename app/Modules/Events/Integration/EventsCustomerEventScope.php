<?php

declare(strict_types=1);

namespace App\Modules\Events\Integration;

use App\Modules\Customers\Domain\CustomerEventScope;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Customers port (spec § 1.6): ids of customers having an event `$user` can see. */
final class EventsCustomerEventScope implements CustomerEventScope
{
    public function __construct(private readonly EventVisibility $visibility) {}

    public function customerIdsWithVisibleEvents(User $user): Builder
    {
        return $this->visibility->scope(DB::table('events')->select('events.customer_id'), $user);
    }
}
