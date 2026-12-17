<?php

declare(strict_types=1);

namespace App\Modules\Events\Http\Admin;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\JsonObject;

/**
 * Console `CatEvent` (spec § 6.5) plus `version` and the read-only app fields
 * (MOBILE_APP_INTEGRATION rows 19–21). Optional console keys are omitted when
 * empty. Built from an allow-list.
 *
 * @phpstan-import-type Link from EventAttachments
 */
final class CatEventPresenter
{
    /**
     * @param  list<Link>|null  $attachments  null = load them
     * @return array<string, mixed>
     */
    public static function present(Event $e, ?array $attachments = null): array
    {
        $attachments ??= EventAttachments::forEvents([$e->id])[$e->id] ?? [];

        $optional = array_filter([
            'reference' => $e->reference,
            'date' => $e->dateString(),
            'startTime' => $e->start_time,
            'endTime' => $e->end_time,
            'guestCount' => $e->guest_count,
            'venueName' => $e->venue_name,
            'createdByStaffId' => $e->created_by_staff_id,
            'assignedExecutiveId' => $e->assigned_executive_id,
            'requirementsVerifiedAt' => $e->requirements_verified_at?->toIso8601ZuluString(),
            'cancelledAt' => $e->cancelled_at?->toIso8601ZuluString(),
            'cancellationReason' => $e->cancellation_reason,
            'closedAt' => $e->closed_at?->toIso8601ZuluString(),
            'submittedAt' => $e->submitted_at?->toIso8601ZuluString(),
            'customerVisibleNotes' => $e->customer_visible_notes,
            'customCategoryName' => $e->custom_category_name,
            'categorySchemaVersion' => $e->category_schema_version,
        ], fn ($v) => $v !== null);

        return [
            'id' => $e->id,
            'customerId' => $e->customer_id,
            'name' => $e->name,
            'categoryId' => $e->category_id ?? '',
            'dateFlexible' => $e->date_flexible,
            'location' => $e->location,
            ...EventCoordinates::present($e),
            'setting' => $e->setting->value,
            'description' => $e->description,
            'budget' => self::budget($e),
            'preferences' => $e->preferences,
            'attachments' => EventAttachments::present($attachments, 'admin'),
            'leadSource' => $e->lead_source->value,
            'priority' => $e->priority->value,
            'clarificationOpen' => $e->clarification_open,
            'isDraft' => $e->is_draft,
            'createdAt' => $e->created_at?->toIso8601ZuluString(),
            'updatedAt' => $e->updated_at?->toIso8601ZuluString(),
            'lastActivityAt' => $e->last_activity_at->toIso8601ZuluString(),
            'version' => $e->version,
            // App-side fields, read-only in the console today (decision 13 lets staff edit them).
            'dateUndecided' => $e->date_undecided,
            'alternativeDates' => $e->alternative_dates,
            'locationUndecided' => $e->location_undecided,
            'venueKind' => $e->venue_kind->value,
            'venueAddress' => $e->venue_address,
            'otherServicesNote' => $e->other_services_note,
            'needsServiceHelp' => $e->needs_service_help,
            'categoryAnswers' => JsonObject::out($e->category_answers),
            ...$optional,
        ];
    }

    /** @return array<string, mixed> console `EventBudget` (optional amounts omitted) */
    public static function budget(Event $e): array
    {
        return array_filter([
            'mode' => $e->budget_mode->value,
            'amount' => $e->budget_amount,
            'rangeMin' => $e->budget_min,
            'rangeMax' => $e->budget_max,
            'flexible' => $e->budget_flexible,
        ], fn ($v) => $v !== null);
    }
}
