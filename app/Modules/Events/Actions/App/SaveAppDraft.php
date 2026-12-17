<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\EventSetting;
use App\Modules\Events\Domain\VenueKind;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `PUT|PATCH /app/events/{id}` (spec § 6.6 "Save draft"): access → version
 * (required, decision 17: 428/400/409) → not a draft 409 → draft-level checks.
 * Present keys are written (absent keys unchanged, for both verbs); draft
 * service requests follow `serviceCategoryIds` (new rows created, removed
 * rows hard-deleted, answers from `serviceAnswers`); attachments are
 * replaced by the list sent. Version +1. No audit per save.
 */
final class SaveAppDraft
{
    public const SUBMITTED = 'This event has already been submitted.';

    public function __construct(private readonly AppEventAccess $access) {}

    public function __invoke(Request $request, CustomerAccount $account, string $id): Event
    {
        $event = $this->access->findOrFail($account, $id);
        VersionCheck::assert($request, $event, required: true);
        if (! $event->is_draft) {
            throw Errors::conflict(self::SUBMITTED);
        }
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();
        $in = AppDraftInput::parse($body, $account);

        return DB::transaction(function () use ($request, $account, $id, $in): Event {
            $event = $this->access->findOrFail($account, $id, lock: true);
            VersionCheck::assert($request, $event, required: true);
            if (! $event->is_draft) {
                throw Errors::conflict(self::SUBMITTED);
            }
            $customer = $this->access->owner($account);

            $this->apply($event, $in);
            $event->last_activity_at = Carbon::now();
            $event->updated_at = Carbon::now();
            $event->save();

            if (array_key_exists('serviceCategoryIds', $in) || array_key_exists('serviceAnswers', $in)) {
                /** @var list<string>|null $ids */
                $ids = $in['serviceCategoryIds'] ?? null;
                /** @var array<string, array<string, mixed>> $answers */
                $answers = $in['serviceAnswers'] ?? [];
                $this->syncServices($event, $ids, $answers, array_key_exists('serviceAnswers', $in));
            }
            if (array_key_exists('attachments', $in)) {
                /** @var list<array{attachment: Attachment, serviceCategoryId: string|null}> $links */
                $links = $in['attachments'];
                DB::table('event_attachments')->where('event_id', $event->id)->delete();
                foreach ($links as $l) {
                    EventAttachments::link($event->id, $l['attachment']->id, 'customer', $customer->id, $l['serviceCategoryId']);
                }
            }

            return $event->refresh();
        });
    }

    /** @param array<string, mixed> $in */
    private function apply(Event $e, array $in): void
    {
        EventCoordinates::apply($e, $in);
        $map = [
            'name' => 'name', 'customCategoryName' => 'custom_category_name', 'location' => 'location', 'venueName' => 'venue_name',
            'venueAddress' => 'venue_address', 'otherServicesNote' => 'other_services_note', 'description' => 'description',
            'dateUndecided' => 'date_undecided', 'dateFlexible' => 'date_flexible', 'locationUndecided' => 'location_undecided',
            'needsServiceHelp' => 'needs_service_help', 'categoryId' => 'category_id', 'startTime' => 'start_time', 'endTime' => 'end_time',
            'guestCount' => 'guest_count', 'wizardStep' => 'wizard_step', 'alternativeDates' => 'alternative_dates',
            'categoryAnswers' => 'category_answers',
        ];
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $in)) {
                $e->setAttribute($column, $in[$key]);
            }
        }
        if (array_key_exists('date', $in)) {
            $e->date = is_string($in['date']) ? Carbon::parse($in['date']) : null;
        }
        if (($in['setting'] ?? null) instanceof EventSetting) {
            $e->setting = $in['setting'];
        }
        if (($in['venueKind'] ?? null) instanceof VenueKind) {
            $e->venue_kind = $in['venueKind'];
        }
        if (is_array($in['budget'] ?? null)) {
            $b = $in['budget'];
            $e->budget_mode = $b['mode'] instanceof BudgetMode ? $b['mode'] : BudgetMode::Undecided;
            $e->budget_amount = is_int($b['amount']) ? $b['amount'] : null;
            $e->budget_min = is_int($b['min']) ? $b['min'] : null;
            $e->budget_max = is_int($b['max']) ? $b['max'] : null;
            $e->budget_flexible = (bool) $b['flexible'];
        }
    }

    /**
     * @param  list<string>|null  $ids  null = keep the current set
     * @param  array<string, array<string, mixed>>  $answers
     */
    private function syncServices(Event $event, ?array $ids, array $answers, bool $answersSent): void
    {
        $existing = ServiceRequest::query()->where('event_id', $event->id)->get()->keyBy('service_category_id');
        $ids ??= array_values(array_map('strval', $existing->keys()->all()));

        // Removed services: drafts have no history worth keeping.
        $removed = $existing->keys()->diff($ids)->all();
        if ($removed !== []) {
            ServiceRequest::query()->where('event_id', $event->id)->whereIn('service_category_id', $removed)->delete();
        }

        $services = ServiceCategory::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $order => $serviceId) {
            $sr = $existing->get($serviceId);
            $service = $services->get($serviceId);
            if ($sr === null) {
                if ($service === null) {
                    continue;
                }
                $sr = new ServiceRequest;
                $sr->event_id = $event->id;
                $sr->service_category_id = $serviceId;
                $sr->form_schema_key = $service->form_schema_key;
                $sr->schema_version = FormSchema::latestPublished($service->form_schema_key)->version ?? 1;
                $sr->answers = [];
                $sr->notes = '';
            }
            $sr->sort_order = $order;
            if ($answersSent && array_key_exists($serviceId, $answers)) {
                $sr->answers = $answers[$serviceId];
            }
            $sr->save();
        }
    }
}
