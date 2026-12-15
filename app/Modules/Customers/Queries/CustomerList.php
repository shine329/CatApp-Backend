<?php

declare(strict_types=1);

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/customers` (mock `listCustomers`, M1 spec § 4.3).
 *
 *   - merged records only when `status=merged` is asked for;
 *   - visibility filter (§ 1.6);
 *   - filters `status`, `executiveId`, `leadSource`, `city` (case-insensitive);
 *   - `search`: name, reference, city (substring); with `customers.contact.view`
 *     also phone (≥ 10 digits → exact number, exactly 4 digits → last four)
 *     and email (exact, case-insensitive). Phone and email are encrypted, so
 *     they cannot be substring-matched;
 *   - sort by a `CustomerRow` key, default `lastInteractionAt desc`.
 */
final class CustomerList
{
    /** Public sort key => column (null: delegated to CustomerEvents). */
    private const SORTS = [
        'reference' => 'customers.reference',
        'name' => 'customers.name',
        'city' => 'customers.city',
        'leadSource' => 'customers.lead_source',
        'status' => 'customers.status',
        'lastInteractionAt' => 'customers.last_interaction_at',
        'createdAt' => 'customers.created_at',
        'phone' => 'customers.phone_last4',
        'executive' => null,
        'eventCount' => null,
        'activeEvents' => null,
        'bookedValue' => null,
    ];

    public function __construct(
        private readonly CustomerVisibility $visibility,
        private readonly CustomerEvents $events,
    ) {}

    /** @return LengthAwarePaginator<int, Customer> */
    public function paginate(ListQuery $list, User $viewer): LengthAwarePaginator
    {
        $query = Customer::query()->with('executive');

        $status = $list->string('status');
        if ($status !== null) {
            if (CustomerStatus::tryFrom($status) === null) {
                throw ValidationException::withMessages(['status' => ['Unknown status.']]);
            }
            $query->where('customers.status', $status);
        } else {
            $query->where('customers.status', '<>', CustomerStatus::Merged->value);
        }

        $this->visibility->scope($query, $viewer);

        if (($executiveId = $list->string('executiveId')) !== null) {
            $query->where('customers.assigned_executive_id', $executiveId);
        }
        if (($source = $list->string('leadSource')) !== null) {
            if (LeadSource::tryFrom($source) === null) {
                throw ValidationException::withMessages(['leadSource' => ['Unknown lead source.']]);
            }
            $query->where('customers.lead_source', $source);
        }
        if (($city = $list->string('city')) !== null) {
            $query->whereRaw('lower(customers.city) = ?', [mb_strtolower(trim($city))]);
        }
        if ($list->search !== null) {
            $this->search($query, $list->search, $this->visibility->canSeeContact($viewer));
        }

        $this->sort($query, $list);

        /** @var LengthAwarePaginator<int, Customer> $page */
        $page = $list->paginate($query);

        return $page;
    }

    /** @param Builder<Customer> $query */
    private function search(Builder $query, string $search, bool $contact): void
    {
        $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        $digits = preg_replace('/\D/', '', $search) ?? '';
        $phone = strlen($digits) >= 10 ? CustomerPhone::normalize($search) : null;

        $query->where(function (Builder $q) use ($like, $contact, $search, $digits, $phone): void {
            $q->whereRaw('lower(customers.name) like ?', [$like])
                ->orWhereRaw('lower(customers.reference) like ?', [$like])
                ->orWhereRaw('lower(customers.city) like ?', [$like]);

            if (! $contact) {
                return;
            }
            if ($phone !== null) {
                $q->orWhere('customers.phone_hash', CustomerPhone::hash($phone));
            } elseif (preg_match('/^\d{4}$/', trim($search)) === 1) {
                $q->orWhere('customers.phone_last4', $digits);
            }
            if (str_contains($search, '@')) {
                $q->orWhere('customers.email_hash', Customer::emailHash($search));
            }
        });
    }

    /** @param Builder<Customer> $query */
    private function sort(Builder $query, ListQuery $list): void
    {
        $key = $list->sort ?? 'lastInteractionAt';
        $dir = $list->sort === null ? 'desc' : $list->dir;

        if (! array_key_exists($key, self::SORTS)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys(self::SORTS)).'.']]);
        }

        $column = self::SORTS[$key];
        if ($key === 'executive') {
            $query->orderBy(
                DB::table('users')->select('name')->whereColumn('users.id', 'customers.assigned_executive_id')->limit(1),
                $dir,
            );
        } elseif ($column === null) {
            /** @var 'eventCount'|'activeEvents'|'bookedValue' $key */
            $this->events->orderByMetric($query, $key, $dir);
        } elseif ($key === 'lastInteractionAt' && DB::getDriverName() === 'pgsql') {
            // Customers never contacted go last in both directions.
            $query->orderByRaw("customers.last_interaction_at {$dir} nulls last");
        } else {
            $query->orderBy($column, $dir);
        }

        $query->orderBy('customers.id', $dir);
    }
}
