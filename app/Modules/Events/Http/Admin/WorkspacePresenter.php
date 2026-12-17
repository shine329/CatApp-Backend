<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Catalog\Http\Admin\EventCategoryResource;
use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\NextAction;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Support\EventGraphs;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Support\ProposalSummaries;
use App\Modules\Quotations\Support\QuotationSummaries;

/**
 * Console `EventWorkspace` (spec § 6.5, mock `getEventWorkspace`).
 * Quotations (submitted only, never partner drafts), proposals and customer
 * decisions come from the M2 modules (spec § 7.6); bookings, payments and
 * conversations are empty until M3–M4; `financial` (zeros) only with
 * `internal.finance.view`;
 * customer phone/email only with `customers.contact.view`.
 */
final class WorkspacePresenter
{
    public const ACTIVITY_LIMIT = 200;

    private const OMIT_WHEN_NULL = ['category', 'executive', 'createdBy', 'financial'];

    /** @return array<string, mixed> */
    public static function present(Event $event, User $viewer): array
    {
        $event->load(['customer', 'category.recommendedServices', 'executive', 'createdByStaff', 'serviceRequests']);
        $graph = EventGraphs::of($event);
        $next = NextAction::for($graph, $event->status_internal, BusinessDate::today());

        $seeContact = $viewer->hasAnyPermission('customers.contact.view');
        $seeFinance = $viewer->hasAnyPermission('internal.finance.view');
        $assignedOrAll = $viewer->hasAnyPermission('events.view.all') || $event->assigned_executive_id === $viewer->id;
        $c = $event->customer;

        $out = [
            'event' => CatEventPresenter::present($event),
            'status' => $event->status_internal->value,
            'nextAction' => $next,
            'category' => $event->category !== null ? (new EventCategoryResource($event->category))->resolve() : null,
            'customer' => array_filter([
                'id' => $c->id,
                'reference' => $c->reference,
                'name' => $c->name,
                'city' => $c->city,
                'leadSource' => $c->lead_source->value,
                'preferences' => $c->preferences,
                'phone' => $seeContact ? $c->phone_e164 : null,
                'email' => $seeContact ? $c->email : null,
            ], fn ($v) => $v !== null),
            'executive' => UserRef::of($event->executive),
            'createdBy' => UserRef::of($event->createdByStaff),
            'serviceRequests' => ServiceRequestPresenter::views($event->serviceRequests),
            'quotations' => QuotationSummaries::forEvent($event->id),
            'proposals' => ProposalSummaries::forEvent($event->id, $viewer),
            'decisions' => ProposalSummaries::decisionsForEvent($event->id),
            'bookings' => [],
            'payments' => [],
            'tasks' => array_values(Task::query()->where('event_id', $event->id)->orderByDesc('created_at')->orderByDesc('id')->get()
                ->map(fn (Task $t): array => $t->toConsole())->all()),
            'conversations' => [],
            'activity' => array_values(ActivityEntry::query()->where('event_id', $event->id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get()
                ->map(fn (ActivityEntry $a): array => $a->toConsole())->all()),
            'financial' => $seeFinance ? [
                'bookedValue' => 0, 'partnerPayable' => 0, 'expectedRevenue' => 0, 'received' => 0, 'outstanding' => 0, 'refunds' => 0,
            ] : null,
            'updatedAt' => $event->updated_at?->toIso8601ZuluString(),
            'version' => $event->version,
            'permissions' => [
                'edit' => $viewer->hasAnyPermission('events.edit') && $assignedOrAll,
                'assign' => $viewer->hasAnyPermission('events.assign'),
                'requestQuotes' => $viewer->hasAnyPermission('quotations.request') && $assignedOrAll,
                'review' => $viewer->hasAnyPermission('quotations.review') && $assignedOrAll,
                'createProposal' => $viewer->hasAnyPermission('proposals.create') && $assignedOrAll,
                'publish' => $viewer->hasAnyPermission('proposals.publish') && $assignedOrAll,
                'confirmBookings' => $viewer->hasAnyPermission('bookings.confirm'),
                'cancel' => $viewer->hasAnyPermission('events.cancel'),
                'seeFinance' => $seeFinance,
                'seeContact' => $seeContact,
            ],
        ];

        // These are left out rather than sent as null; other nulls stay.
        return array_filter(
            $out,
            fn (mixed $v, string $key): bool => $v !== null || ! in_array($key, self::OMIT_WHEN_NULL, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
