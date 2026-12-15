<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Customers\Actions\EnsureCustomerForAccount;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\VenueKind;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /app/events` (spec § 6.6 "Create draft"): ensures the CRM customer
 * (§ 4.2), then inserts an empty draft without a reference. Audit
 * `event.created` (actor: the customer); no activity.
 */
final class CreateAppDraft
{
    public function __construct(private readonly EnsureCustomerForAccount $ensure) {}

    public function __invoke(CustomerAccount $account, mixed $categoryId): Event
    {
        if ($categoryId !== null && $categoryId !== '') {
            if (! is_string($categoryId) || ! EventCategory::query()->whereKey($categoryId)->where('active', true)->exists()) {
                throw Errors::invalid(['categoryId' => ['Choose an event type.']], 'Choose an event type.');
            }
        } else {
            $categoryId = null;
        }

        return DB::transaction(function () use ($account, $categoryId): Event {
            $customer = ($this->ensure)($account);

            $event = new Event;
            $event->customer_id = $customer->id;
            $event->name = '';
            $event->category_id = $categoryId;
            $event->lead_source = LeadSource::MobileApp;
            $event->priority = Priority::Normal;
            $event->setting = EventSetting::Undecided;
            $event->venue_kind = VenueKind::Undecided;
            $event->budget_mode = BudgetMode::Undecided;
            $event->budget_flexible = true;
            $event->is_draft = true;
            $event->last_activity_at = Carbon::now();
            $event->save();

            Audit::record(
                'event.created',
                $event,
                after: ['onBehalf' => false, 'leadSource' => LeadSource::MobileApp->value, 'draft' => true],
                actor: $account,
                entityLabel: 'Draft',
            );

            return $event->refresh();
        });
    }
}
