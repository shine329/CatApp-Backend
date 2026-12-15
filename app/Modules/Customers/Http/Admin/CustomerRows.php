<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Admin;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Models\Customer;

/**
 * Console `CustomerRow` (M1 spec § 4.3). Event figures for a whole page come
 * from one `CustomerEvents::summaries()` call. Needs `executive` loaded.
 */
final class CustomerRows
{
    public function __construct(private readonly CustomerEvents $events) {}

    /**
     * @param  iterable<Customer>  $customers
     * @return list<array<string, mixed>>
     */
    public function map(iterable $customers, bool $contactVisible): array
    {
        $list = [];
        foreach ($customers as $c) {
            $list[] = $c;
        }
        $summaries = $list === [] ? [] : $this->events->summaries(array_map(fn (Customer $c): string => $c->id, $list));

        return array_map(function (Customer $c) use ($summaries, $contactVisible): array {
            $s = $summaries[$c->id] ?? ['eventCount' => 0, 'activeEvents' => 0, 'bookedValue' => 0];

            return array_filter([
                'id' => $c->id,
                'reference' => $c->reference,
                'name' => $c->name,
                'phone' => $contactVisible ? $c->phone_e164 : CustomerPhone::mask($c->phone_last4),
                'email' => $contactVisible ? $c->email : null,
                'city' => $c->city,
                'leadSource' => $c->lead_source->value,
                'eventCount' => $s['eventCount'],
                'activeEvents' => $s['activeEvents'],
                'bookedValue' => $s['bookedValue'],
                'executive' => UserRef::of($c->executive),
                'lastInteractionAt' => $c->last_interaction_at?->toIso8601ZuluString(),
                'status' => $c->status->value,
            ], fn ($v) => $v !== null);
        }, $list);
    }
}
