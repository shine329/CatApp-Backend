<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Admin;

use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\InternalNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `Customer` (catapp-admin `core/models/people.ts`) + `appLinked` and
 * `version`. Without `customers.contact.view` the phone is masked and the
 * email omitted (M1 spec § 4.3). Needs `addresses` and `notes` loaded.
 *
 * @property Customer $resource
 */
final class CustomerResource extends JsonResource
{
    public function __construct(Customer $resource, private readonly bool $contactVisible)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->resource;

        return array_filter([
            'id' => $c->id,
            'reference' => $c->reference,
            'name' => $c->name,
            'phone' => $this->contactVisible ? $c->phone_e164 : CustomerPhone::mask($c->phone_last4),
            'email' => $this->contactVisible ? $c->email : null,
            'city' => $c->city,
            'addresses' => $c->addresses->map(fn (CustomerAddress $a): array => array_filter([
                'id' => $a->id,
                'label' => $a->label,
                'line1' => $a->line1,
                'line2' => $a->line2,
                'city' => $a->city,
                'state' => $a->state,
                'pincode' => $a->postal_code,
            ], fn ($v) => $v !== null))->values()->all(),
            'leadSource' => $c->lead_source->value,
            'status' => $c->status->value,
            'assignedExecutiveId' => $c->assigned_executive_id,
            'preferences' => $c->preferences,
            'internalNotes' => $c->notes->map(fn (InternalNote $n): array => [
                'id' => $n->id,
                'text' => $n->text,
                'authorId' => $n->author_id ?? 'system',
                'authorName' => $n->author_name,
                'at' => $n->created_at->toIso8601ZuluString(),
            ])->values()->all(),
            'createdAt' => $c->created_at?->toIso8601ZuluString(),
            'lastInteractionAt' => $c->last_interaction_at?->toIso8601ZuluString(),
            'mergedIntoId' => $c->merged_into_id,
            'createdBy' => $c->created_by_id ?? 'system',
            'appLinked' => $c->isAppLinked(),
            'version' => $c->version,
        ], fn ($v) => $v !== null);
    }
}
