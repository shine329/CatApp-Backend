<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Events\Domain\Eligibility;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/service-requests/{id}/invitations` (mock
 * `sendQuotationRequests`, M2 spec § 4.2). Order of checks: service request
 * (404) → event access (404) → service cancelled (409) → requirements not
 * verified (409) → event closed/cancelled (409, addition) → `partnerIds`
 * empty (422) → deadline (422) → unknown partners (422, addition).
 *
 * Per partner, in input order: hard blocks (not verified, account not
 * active, service not offered) and partners already invited are skipped
 * with a message; others get a `sent` invitation (matched by eligibility, or
 * `manual` with the eligibility reasons), an outbox `quotation_request` to
 * the partner's active users, internal activity and audit `partner.invited`.
 * The service request's quotation deadline is always set; when at least one
 * was sent, `request-quotes:` completes and `followup-partners:` opens.
 * Idempotency (required) is handled by the route middleware.
 */
final class SendQuotationRequests
{
    public const SERVICE_CANCELLED = 'This service was cancelled.';

    public const NOT_VERIFIED = 'Verify the requirements with the customer before requesting quotations.';

    public const EVENT_CLOSED = 'Closed or cancelled events cannot be changed.';

    public const NO_PARTNERS = 'Select at least one partner.';

    public const PAST_DEADLINE = 'The quotation deadline must be in the future.';

    /** Eligibility reasons that never allow sending (mock "hard rules"). */
    private const HARD_BLOCK_PREFIXES = ['Not verified', 'Account ', 'Does not offer this service'];

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    /** @return array{sent: int, skipped: list<string>} */
    public function __invoke(string $serviceRequestId, mixed $partnerIds, mixed $deadline, User $actor): array
    {
        $sr = $this->visibility->findServiceRequestOrFail($serviceRequestId, $actor);

        return DB::transaction(function () use ($sr, $partnerIds, $deadline, $actor): array {
            /** @var ServiceRequest $sr */
            $sr = ServiceRequest::query()->whereKey($sr->id)->lockForUpdate()->firstOrFail();
            /** @var Event $event */
            $event = Event::query()->whereKey($sr->event_id)->lockForUpdate()->firstOrFail();

            if ($sr->isCancelled()) {
                throw Errors::conflict(self::SERVICE_CANCELLED);
            }
            if ($event->requirements_verified_at === null) {
                throw Errors::conflict(self::NOT_VERIFIED);
            }
            if (! $event->isOpen() || $event->is_draft) {
                throw Errors::conflict(self::EVENT_CLOSED);
            }
            $ids = self::partnerIds($partnerIds);
            $due = self::deadline($deadline);
            $partners = self::partners($ids);

            $date = $event->dateString();
            $availability = $date === null ? new Collection : PartnerAvailability::query()
                ->whereIn('partner_id', $ids)->whereDate('date', $date)->get();
            $results = Eligibility::evaluate($sr->service_category_id, $event->location, $date, $partners, $availability, $date === null ? [] : PartnerBookings::capacityOnDate($ids, $date), EventCoordinates::point($event));

            $service = CatalogNames::service($sr->service_category_id);
            $latestRevision = InvitationAccess::latestRevision($sr->id);
            $dueIso = $due->toIso8601ZuluString();
            $skipped = [];
            $sent = 0;

            foreach ($results as $r) {
                $p = $r['partner'];
                $hard = array_values(array_filter($r['reasons'], fn (string $reason): bool => self::isHardBlock($reason)));
                if ($hard !== []) {
                    $skipped[] = "{$p->business_name}: ".implode(', ', $hard);

                    continue;
                }
                $invited = QuotationRequest::query()
                    ->where('service_request_id', $sr->id)
                    ->where('partner_id', $p->id)
                    ->whereNotIn('status', ['withdrawn_by_admin', 'expired'])
                    ->exists();
                if ($invited) {
                    $skipped[] = "{$p->business_name}: already invited";

                    continue;
                }

                $inv = new QuotationRequest;
                $inv->service_request_id = $sr->id;
                $inv->event_id = $event->id;
                $inv->partner_id = $p->id;
                $inv->status = InvitationStatus::Sent;
                $inv->sent_at = Carbon::now();
                $inv->sent_by_id = $actor->id;
                $inv->deadline = $due;
                $inv->requirement_version_seen = $latestRevision;
                $inv->matched_by = $r['eligible'] ? QuotationRequest::MATCHED_AUTO : QuotationRequest::MATCHED_MANUAL;
                $inv->manual_reasons = $r['eligible'] ? [] : $r['reasons'];
                $inv->save();
                $sent++;

                Outbox::toUsers(
                    SourcingOutbox::QUOTATION_REQUEST,
                    InvitationAccess::partnerUsers($p->id),
                    'Quotation request '.($sr->reference ?? ''),
                    "{$service} · {$event->location}".($date !== null ? " · {$date}" : '').'. Respond by '.substr($dueIso, 0, 10).'.',
                    "/partner/requests/{$inv->id}",
                    "invite:{$inv->id}",
                    $actor,
                    ['invitationId' => $inv->id],
                );
                SourcingOutbox::alertRequest($inv, $event, $sr->service_category_id);
                EventActivity::record(
                    $event->id,
                    'invitation',
                    $inv->id,
                    "Quotation requested from {$p->business_name}",
                    "{$service} · deadline ".$due->copy()->utc()->format('Y-m-d H:i')
                        .($r['eligible'] ? '' : ' · manual selection: '.implode(', ', $r['reasons'])),
                    ActivityActor::staff($actor),
                );
                Audit::record('partner.invited', $sr, after: ['partner' => $p->reference, 'deadline' => $dueIso], entityLabel: $sr->reference);
            }

            $sr->quotation_deadline = $due;
            $sr->save();

            if ($sent > 0) {
                $this->tasks->complete("request-quotes:{$sr->id}");
                $this->tasks->open(
                    "followup-partners:{$sr->id}",
                    "Follow up partner quotations: {$service}",
                    ($sr->reference ?? '').' — deadline '.substr($dueIso, 0, 10),
                    $event->id,
                    ['type' => 'service_request', 'id' => $sr->id, 'label' => $sr->reference],
                    $event->assigned_executive_id,
                    dueInHours: max(1, (int) round(($due->getTimestamp() - Carbon::now()->getTimestamp()) / 3600)),
                );
            }

            $this->status->refresh($event);

            return ['sent' => $sent, 'skipped' => $skipped];
        });
    }

    public static function isHardBlock(string $reason): bool
    {
        foreach (self::HARD_BLOCK_PREFIXES as $prefix) {
            if (str_starts_with($reason, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return non-empty-list<string> distinct ids, input order */
    private static function partnerIds(mixed $value): array
    {
        if ($value === null || $value === [] || $value === '') {
            throw Errors::invalid(['partnerIds' => [self::NO_PARTNERS]], self::NO_PARTNERS);
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > 100
            || array_filter($value, fn ($v): bool => ! is_string($v) || $v === '' || strlen($v) > 64) !== []) {
            throw Errors::invalid(['partnerIds' => ['Send up to 100 partner ids']]);
        }
        /** @var non-empty-list<string> $ids */
        $ids = array_values(array_unique($value));

        return $ids;
    }

    private static function deadline(mixed $value): Carbon
    {
        $pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/';
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw Errors::invalid(['deadline' => [is_string($value) && $value !== '' ? 'Use an ISO 8601 date and time' : 'Required']], self::PAST_DEADLINE);
        }
        try {
            $due = Carbon::parse($value)->utc();
        } catch (\Throwable) {
            throw Errors::invalid(['deadline' => ['Use an ISO 8601 date and time']], self::PAST_DEADLINE);
        }
        if ($due->lessThanOrEqualTo(Carbon::now())) {
            throw Errors::invalid(['deadline' => ['In the past']], self::PAST_DEADLINE);
        }

        return $due;
    }

    /**
     * The partners in input order, with their services.
     *
     * @param  non-empty-list<string>  $ids
     * @return list<ServicePartner>
     */
    public static function partners(array $ids): array
    {
        $found = ServicePartner::query()->with('services')->whereIn('id', $ids)->get()->keyBy('id');
        $partners = [];
        $unknown = [];
        foreach ($ids as $id) {
            $p = $found->get($id);
            if ($p === null) {
                $unknown[] = $id;
            } else {
                $partners[] = $p;
            }
        }
        if ($unknown !== []) {
            throw Errors::invalid(['partnerIds' => ['Unknown partner: '.implode(', ', $unknown)]]);
        }

        return $partners;
    }
}
