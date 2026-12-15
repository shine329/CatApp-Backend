<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Domain\FormAnswerValidator;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\CustomerTouch;
use App\Modules\Events\Actions\Support\OnSubmitted;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Domain\BudgetMode;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\CustomerAccount;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /app/events/{id}/submit` (spec § 6.6 "Submit", the M1 outcome).
 * Idempotency is handled by the `idempotent:required` route middleware.
 * access → not a draft 409 → mobile `validateForSubmission` (422, message =
 * first error) → one transaction: references, service requests with
 * filtered answers and revision 1, category answers, submitted, customer
 * touch, customer-visible activity, audit, `onSubmitted`, recompute.
 */
final class SubmitAppEvent
{
    public function __construct(
        private readonly AppEventAccess $access,
        private readonly OnSubmitted $onSubmitted,
        private readonly EventStatusRefresher $status,
        private readonly FormAnswerValidator $validator,
    ) {}

    public function __invoke(CustomerAccount $account, string $id): Event
    {
        return DB::transaction(function () use ($account, $id): Event {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if (! $event->is_draft) {
                throw Errors::conflict(SaveAppDraft::SUBMITTED);
            }
            $customer = $this->access->owner($account);
            $srs = ServiceRequest::query()->with('category')->where('event_id', $event->id)->whereNull('cancelled_at')->orderBy('sort_order')->get();

            $category = $event->category_id !== null ? EventCategory::query()->find($event->category_id) : null;
            $categorySchema = $category?->questions_schema_key !== null ? FormSchema::latestPublished($category->questions_schema_key) : null;

            $this->validate($event, $category, $categorySchema, $srs);

            // 1–2. References and filtered answers.
            $event->reference = ReferenceNumbers::next('EVT');
            $n = 0;
            foreach ($srs as $sr) {
                $schema = FormSchema::latestPublished($sr->form_schema_key);
                $answers = $schema !== null ? $this->validator->visibleAnswers($schema->activeFields(), $sr->answers) : $sr->answers;
                $sr->reference = "{$event->reference}-S".(++$n);
                $sr->answers = $answers;
                $sr->schema_version = $schema->version ?? $sr->schema_version;
                $sr->save();
                ServiceRequests::appendRevision($sr, $answers, $sr->notes, ChangedBy::customer($customer), null, false);
            }
            if ($categorySchema !== null) {
                $event->category_answers = $this->validator->visibleAnswers($categorySchema->activeFields(), $event->category_answers);
                $event->category_schema_version = $categorySchema->version;
            }

            // 3. Submitted.
            $now = Carbon::now();
            $event->is_draft = false;
            $event->submitted_at = $now;
            $event->last_activity_at = $now;
            $event->save();

            // 4–6.
            CustomerTouch::interacted($customer->id, true);
            EventActivity::record($event->id, 'event', $event->id, 'Event request submitted', "Reference {$event->reference}", ActivityActor::customer($customer), internal: false);
            Audit::record('event.submitted', $event, after: ['reference' => $event->reference, 'services' => $srs->count()], actor: $account, entityLabel: $event->reference);

            // 7–8.
            ($this->onSubmitted)($event, null);
            $this->status->refresh($event);

            return $event->refresh();
        });
    }

    /**
     * Mobile `EventValidator.validateForSubmission` (§ 6.4, app messages).
     *
     * @param  Collection<int, ServiceRequest>  $srs
     */
    private function validate(Event $e, ?EventCategory $category, ?FormSchema $categorySchema, Collection $srs): void
    {
        $errors = [];

        if ($category === null) {
            $errors['categoryId'] = 'Choose an event type.';
        } elseif ($category->is_custom && trim((string) $e->custom_category_name) === '') {
            $errors['customCategoryName'] = 'Tell us what kind of event it is.';
        }

        $name = trim($e->name);
        if ($name === '') {
            $errors['name'] = 'Give your event a name.';
        } elseif (mb_strlen($name) > 80) {
            $errors['name'] = 'Keep the name under 80 characters.';
        }

        $date = $e->dateString();
        if (! $e->date_undecided && $date === null) {
            $errors['date'] = 'Choose a date, or mark it as not decided.';
        } elseif ($date !== null && ! $e->date_undecided && $date < BusinessDate::today()) {
            $errors['date'] = 'The event date cannot be in the past.';
        }

        if ($e->guest_count !== null && ($e->guest_count < 1 || $e->guest_count > 100000)) {
            $errors['guestCount'] = 'Enter a guest count between 1 and 100000.';
        }

        if (! $e->location_undecided && trim($e->location) === '') {
            $errors['location'] = 'Enter a city or area, or mark it as not decided.';
        }

        if ($e->start_time !== null && $e->end_time !== null && $e->end_time <= $e->start_time) {
            $errors['endTime'] = 'End time must be after the start time.';
        }

        foreach (FormAnswerValidator::prefixed($this->validator->validateSchema($categorySchema, $e->category_answers), 'category') as $k => $m) {
            $errors[$k] = $m;
        }

        $budgetError = match ($e->budget_mode) {
            BudgetMode::Amount => $e->budget_amount === null || $e->budget_amount <= 0 ? 'Enter an amount, or choose "Not decided yet".' : null,
            BudgetMode::Range => match (true) {
                $e->budget_min === null || $e->budget_max === null => 'Choose a budget range.',
                $e->budget_max < $e->budget_min => 'The maximum must be above the minimum.',
                default => null,
            },
            BudgetMode::Undecided => null,
        };
        if ($budgetError !== null) {
            $errors['budget'] = $budgetError;
        }

        if ($srs->isEmpty() && ! $e->needs_service_help && trim($e->other_services_note) === '') {
            $errors['services'] = 'Choose at least one service, describe what you need, or ask us to help you choose.';
        }
        foreach ($srs as $sr) {
            if (! $sr->category->active) {
                $errors[$sr->service_category_id] = 'One of the chosen services is no longer available.';

                continue;
            }
            $schema = FormSchema::latestPublished($sr->form_schema_key);
            foreach (FormAnswerValidator::prefixed($this->validator->validateSchema($schema, $sr->answers), $sr->service_category_id) as $k => $m) {
                $errors[$k] = $m;
            }
        }

        if (EventAttachments::count($e->id) > EventAttachments::MAX_PER_EVENT) {
            $errors['attachments'] = 'Attach at most 30 files.';
        }

        if ($errors !== []) {
            throw Errors::app($errors);
        }
    }
}
