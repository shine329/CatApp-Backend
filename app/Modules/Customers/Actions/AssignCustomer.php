<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Customers\Support\StaffDirectory;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/customers/{id}/assign` (mock `assignCustomer`): the executive
 * must be an active internal user (422). Merged records cannot be assigned
 * (409, addition). Audit `customer.assigned` before/after `{executive: name}`.
 */
final class AssignCustomer
{
    public function __invoke(Customer $customer, mixed $executiveId): void
    {
        $executive = StaffDirectory::requireActiveInternal($executiveId, 'executiveId');

        DB::transaction(function () use ($customer, $executive): void {
            /** @var Customer $c */
            $c = Customer::query()->with('executive')->lockForUpdate()->findOrFail($customer->id);
            if ($c->isMerged()) {
                throw ErrorResponse::conflict(UpdateCustomer::MERGED);
            }
            if ($c->assigned_executive_id === $executive->id) {
                return;
            }

            $previous = $c->executive;
            $c->assigned_executive_id = $executive->id;
            $c->save();

            Audit::record(
                'customer.assigned',
                $c,
                before: ['executive' => $previous?->name],
                after: ['executive' => $executive->name],
                entityLabel: $c->reference,
            );
        });
    }

    /** For callers that already hold the executive (Events: `assignEvents` sets an empty customer executive). */
    public static function assignIfEmpty(Customer $customer, User $executive): void
    {
        $updated = Customer::query()
            ->whereKey($customer->id)
            ->whereNull('assigned_executive_id')
            ->where('status', '<>', 'merged')
            ->update(['assigned_executive_id' => $executive->id, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

        if ($updated > 0) {
            Audit::record('customer.assigned', $customer, before: ['executive' => null], after: ['executive' => $executive->name], entityLabel: $customer->reference);
        }
    }
}
