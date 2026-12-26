<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Admin;

use App\Modules\Comms\Support\StaffConversations;
use App\Modules\Customers\Actions\AddCustomerNote;
use App\Modules\Customers\Actions\AssignCustomer;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\MergeCustomers;
use App\Modules\Customers\Actions\UpdateCustomer;
use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Customers\Queries\CustomerList;
use App\Modules\Customers\Queries\DuplicateCustomers;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff customer endpoints, `/api/v1/admin/customers` (M1 spec § 4.3). */
final class CustomerController
{
    private const ACTIVITY_LIMIT = 100;

    public function index(Request $request, CustomerList $list): JsonResponse
    {
        $viewer = $this->viewer($request);
        $page = $list->paginate(ListQuery::from($request), $viewer);

        return new JsonResponse([
            'data' => $this->rows()->map($page->items(), $this->visibility()->canSeeContact($viewer)),
            'meta' => ApiResponse::meta($page),
        ]);
    }

    public function show(Request $request, string $id, CustomerEvents $events, DuplicateCustomers $duplicates): JsonResponse
    {
        $viewer = $this->viewer($request);
        $customer = $this->visibility()->findOrFail($id, $viewer);
        $customer->load(['executive', 'addresses', 'notes']);
        $contact = $this->visibility()->canSeeContact($viewer);

        $possible = $customer->isMerged()
            ? []
            : $this->rows()->map($duplicates->visibleMatches($viewer, $customer->name, $customer->email, $customer->phone_e164, $customer->id), $contact);

        return ApiResponse::data([
            'customer' => (new CustomerResource($customer, $contact))->resolve($request),
            'contactVisible' => $contact,
            'executive' => UserRef::of($customer->executive),
            'events' => $events->eventRows($customer, $viewer),
            'quotations' => [],
            'bookings' => $events->bookingRows($customer, $viewer),
            'payments' => [],
            'tickets' => [],
            'conversations' => $viewer->hasAnyPermission('comms.view') ? StaffConversations::forCustomer($customer->id, $viewer) : [],
            'activity' => $events->activity($customer, $viewer, self::ACTIVITY_LIMIT),
            'possibleDuplicates' => $possible,
        ]);
    }

    public function duplicates(Request $request, DuplicateCustomers $duplicates): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'string', 'max:254'],
        ]);
        $viewer = $this->viewer($request);

        $matches = $duplicates->visibleMatches($viewer, $input['name'] ?? null, $input['email'] ?? null, $input['phone'] ?? null);

        return ApiResponse::data($this->rows()->map($matches, $this->visibility()->canSeeContact($viewer)));
    }

    public function store(Request $request, CreateCustomer $create): JsonResponse
    {
        $viewer = $this->viewer($request);
        $customer = $create($request->only(['name', 'phone', 'email', 'city', 'leadSource', 'preferences', 'assignedExecutiveId', 'force']), $viewer);

        return ApiResponse::created($this->resource($customer, $viewer));
    }

    public function update(Request $request, string $id, UpdateCustomer $update): JsonResponse
    {
        $viewer = $this->viewer($request);
        $customer = $this->visibility()->findOrFail($id, $viewer);
        VersionCheck::assert($request, $customer);
        $header = $request->headers->get(VersionCheck::HEADER);

        $customer = $update(
            $customer,
            $request->only(['name', 'phone', 'email', 'city', 'preferences', 'status', 'leadSource', 'addresses']),
            $header !== null && $header !== '' ? (int) $header : null,
            $viewer,
        );

        return ApiResponse::data($this->resource($customer, $viewer));
    }

    public function assign(Request $request, string $id, AssignCustomer $assign): JsonResponse
    {
        $viewer = $this->viewer($request);
        $customer = $this->visibility()->findOrFail($id, $viewer);
        $assign($customer, $request->input('executiveId'));

        return ApiResponse::noContent();
    }

    public function addNote(Request $request, string $id, AddCustomerNote $addNote): JsonResponse
    {
        $viewer = $this->viewer($request);
        $customer = $this->visibility()->findOrFail($id, $viewer);
        $addNote($customer, $request->input('text'), $viewer);

        return ApiResponse::noContent();
    }

    public function merge(Request $request, string $targetId, MergeCustomers $merge): JsonResponse
    {
        $viewer = $this->viewer($request);
        $target = $merge($targetId, $request->input('sourceId'), $request->input('reason'), $viewer);

        return ApiResponse::data($this->resource($target, $viewer));
    }

    private function resource(Customer $customer, User $viewer): CustomerResource
    {
        $customer = $customer->fresh(['addresses', 'notes']) ?? $customer;

        return new CustomerResource($customer, $this->visibility()->canSeeContact($viewer));
    }

    // Resolved per call (not in the constructor): Laravel caches controller instances on the route.
    private function visibility(): CustomerVisibility
    {
        return app(CustomerVisibility::class);
    }

    private function rows(): CustomerRows
    {
        return app(CustomerRows::class);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
