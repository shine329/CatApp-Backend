<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Integration\PartnerBookings;
use App\Modules\Events\Domain\Eligibility;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventCoordinates;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /app/service-requests/{id}/invitations` `{partnerIds}` — the event
 * owner invites partners to quote for one of the event's services, from the
 * app. Same invitation as `SendQuotationRequests` (the partner sees it in
 * the partner portal and quotes through the normal review), with these
 * differences:
 *   - the event must be submitted and open, but its requirements need not be
 *     verified by staff yet;
 *   - the deadline is fixed: `DEADLINE_HOURS` from now;
 *   - at most `MAX_OPEN` open invitations per service from the customer;
 *   - `invited_by_customer_id` is set and `sent_by_id` is null;
 *   - the activity entry is visible to the customer, and the assigned
 *     executive is told.
 * Partners the customer cannot invite (not verified, inactive, not offering
 * the service, already invited) are skipped with a message, as for staff.
 */
final class InvitePartnersFromApp
{
    public const DEADLINE_HOURS = 72;

    public const MAX_OPEN = 5;

    public const NOT_FOUND = 'Service not found.';

    public const SERVICE_CANCELLED = 'This service was cancelled.';

    public const NOT_SUBMITTED = 'Submit your event before inviting partners.';

    public const EVENT_CLOSED = 'Closed or cancelled events cannot be changed.';

    public const NO_PARTNERS = 'Choose at least one partner.';

    public function __construct(
        private readonly AppEventAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    /** @return array{sent: int, skipped: list<string>} */
    public function __invoke(CustomerAccount $account, string $serviceRequestId, mixed $partnerIds): array
    {
        $ids = self::partnerIds($partnerIds);

        $sr = strlen($serviceRequestId) === 26 ? ServiceRequest::query()->find($serviceRequestId) : null;
        if ($sr === null) {
            throw new HttpException(404, self::NOT_FOUND);
        }
        // 404 "Event not found." unless the signed-in customer owns the event.
        $this->access->findOrFail($account, $sr->event_id);
        $customer = $this->access->owner($account);

        return DB::transaction(function () use ($sr, $ids, $account, $customer): array {
            /** @var ServiceRequest $sr */
            $sr = ServiceRequest::query()->whereKey($sr->id)->lockForUpdate()->firstOrFail();
            /** @var Event $event */
            $event = Event::query()->whereKey($sr->event_id)->lockForUpdate()->firstOrFail();

            if ($event->is_draft) {
                throw Errors::conflict(self::NOT_SUBMITTED);
            }
            if (! $event->isOpen()) {
                throw Errors::conflict(self::EVENT_CLOSED);
            }
            if ($sr->isCancelled()) {
                throw Errors::conflict(self::SERVICE_CANCELLED);
            }

            $partners = SendQuotationRequests::partners($ids);
            $date = $event->dateString();
            $availability = $date === null ? new Collection : PartnerAvailability::query()
                ->whereIn('partner_id', $ids)->whereDate('date', $date)->get();
            $results = Eligibility::evaluate($sr->service_category_id, $event->location, $date, $partners, $availability, $date === null ? [] : PartnerBookings::capacityOnDate($ids, $date), EventCoordinates::point($event));

            $service = CatalogNames::service($sr->service_category_id);
            $latestRevision = InvitationAccess::latestRevision($sr->id);
            $now = Carbon::now();
            $due = $now->copy()->addHours(self::DEADLINE_HOURS);
            $dueIso = $due->toIso8601ZuluString();
            $open = QuotationRequest::query()
                ->where('service_request_id', $sr->id)
                ->whereNotNull('invited_by_customer_id')
                ->whereIn('status', InvitationStatus::openValues())
                ->count();
            $skipped = [];
            $sentNames = [];

            foreach ($results as $r) {
                $p = $r['partner'];
                $hard = array_values(array_filter($r['reasons'], fn (string $reason): bool => SendQuotationRequests::isHardBlock($reason)));
                if ($hard !== []) {
                    $skipped[] = "{$p->business_name}: not available for {$service}";

                    continue;
                }
                $invited = QuotationRequest::query()
                    ->where('service_request_id', $sr->id)
                    ->where('partner_id', $p->id)
                    ->whereNotIn('status', InvitationStatus::closedValues())
                    ->exists();
                if ($invited) {
                    $skipped[] = "{$p->business_name}: already invited";

                    continue;
                }
                if ($open >= self::MAX_OPEN) {
                    $skipped[] = "{$p->business_name}: you can have up to ".self::MAX_OPEN.' open invitations per service';

                    continue;
                }

                $inv = new QuotationRequest;
                $inv->service_request_id = $sr->id;
                $inv->event_id = $event->id;
                $inv->partner_id = $p->id;
                $inv->status = InvitationStatus::Sent;
                $inv->sent_at = $now;
                $inv->sent_by_id = null;
                $inv->invited_by_customer_id = $customer->id;
                $inv->deadline = $due;
                $inv->requirement_version_seen = $latestRevision;
                $inv->matched_by = $r['eligible'] ? QuotationRequest::MATCHED_AUTO : QuotationRequest::MATCHED_MANUAL;
                $inv->manual_reasons = $r['eligible'] ? [] : $r['reasons'];
                $inv->save();
                $open++;
                $sentNames[] = (string) $p->business_name;

                Outbox::toUsers(
                    SourcingOutbox::QUOTATION_REQUEST,
                    InvitationAccess::partnerUsers($p->id),
                    'Quotation request '.($sr->reference ?? ''),
                    "{$service} · {$event->location}".($date !== null ? " · {$date}" : '').'. Respond by '.substr($dueIso, 0, 10).'.',
                    "/partner/requests/{$inv->id}",
                    "invite:{$inv->id}",
                    null,
                    ['invitationId' => $inv->id],
                );
                SourcingOutbox::alertRequest($inv, $event, $sr->service_category_id);
                EventActivity::record(
                    $event->id,
                    'invitation',
                    $inv->id,
                    "Quotation requested from {$p->business_name}",
                    "{$service} · requested by the customer in the app",
                    ActivityActor::customer($customer),
                    internal: false,
                );
                Audit::record('partner.invited', $sr, after: ['partner' => $p->reference, 'deadline' => $dueIso, 'by' => 'customer'], actor: $account, entityLabel: $sr->reference);
            }

            $sent = count($sentNames);
            if ($sent > 0) {
                if ($sr->quotation_deadline === null || $sr->quotation_deadline->lessThan($due)) {
                    $sr->quotation_deadline = $due;
                    $sr->save();
                }
                $event->last_activity_at = $now;
                $event->save();

                $this->tasks->complete("request-quotes:{$sr->id}");
                $this->tasks->open(
                    "followup-partners:{$sr->id}",
                    "Follow up partner quotations: {$service}",
                    ($sr->reference ?? '').' — deadline '.substr($dueIso, 0, 10),
                    $event->id,
                    ['type' => 'service_request', 'id' => $sr->id, 'label' => $sr->reference],
                    $event->assigned_executive_id,
                    dueInHours: self::DEADLINE_HOURS,
                );
                if ($event->assigned_executive_id !== null) {
                    Outbox::toUsers(
                        SourcingOutbox::QUOTATION_REQUEST,
                        [$event->assigned_executive_id],
                        "Customer invited partners for {$service}",
                        $event->label().': '.implode(', ', $sentNames),
                        "/app/events/{$event->id}",
                        "customer-invite:{$sr->id}:".$now->getTimestamp(),
                        null,
                        ['eventId' => $event->id, 'serviceRequestId' => $sr->id],
                    );
                }
                $this->status->refresh($event);
            }

            return ['sent' => $sent, 'skipped' => $skipped];
        });
    }

    /** @return non-empty-list<string> distinct ids, input order */
    private static function partnerIds(mixed $value): array
    {
        if ($value === null || $value === [] || $value === '') {
            throw Errors::invalid(['partnerIds' => [self::NO_PARTNERS]], self::NO_PARTNERS);
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MAX_OPEN
            || array_filter($value, fn ($v): bool => ! is_string($v) || $v === '' || strlen($v) > 64) !== []) {
            throw Errors::invalid(['partnerIds' => ['Choose up to '.self::MAX_OPEN.' partners.']], 'Choose up to '.self::MAX_OPEN.' partners.');
        }
        /** @var non-empty-list<string> $ids */
        $ids = array_values(array_unique($value));

        return $ids;
    }
}
