<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Domain\DecisionKind;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Proposals\Support\ProposalEffects;
use App\Modules\Quotations\Actions\SupersedeCompetingQuotations;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Money\Money;
use App\Shared\Money\ProposalCalculator;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Records a customer decision on the published version of a proposal (mock
 * `recordDecision`, spec § 4.6) — from the app (`mobile_app`) or recorded
 * by staff (`recorded_by_staff`). One transaction; an overdue live proposal
 * is first expired in its own committed step.
 *
 * Acceptance writes the decision and one `accepted_lines` row per accepted
 * line with the figures the mock puts on a booking (decision 1; bookings are
 * M3), supersedes the competing quotations of each accepted service, and
 * opens a `confirm-booking` task per line.
 */
final class RecordCustomerDecision
{
    public const NOT_PUBLISHED = 'This proposal has not been published.';

    public const EVENT_CANCELLED = 'The event is cancelled.';

    // App texts (mobile mock; spec § 4.7).
    public const APP_EXPIRED = 'This proposal has expired. Ask CatApp to refresh it.';

    public const APP_BEING_UPDATED = 'This proposal is being updated. We will let you know when the new version is ready.';

    public const APP_CANNOT_ACCEPT = 'This proposal can no longer be accepted.';

    public const APP_CANNOT_DECLINE = 'This proposal can no longer be declined.';

    public const APP_CANNOT_CHANGE = 'This proposal can no longer be changed.';

    public function __construct(
        private readonly ExpireProposal $expire,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $proposalId, DecisionInput $in): CustomerDecision
    {
        $this->expire->ifDue($proposalId);

        try {
            return DB::transaction(fn (): CustomerDecision => $this->record($proposalId, $in));
        } catch (UniqueConstraintViolationException) {
            // A concurrent acceptance of the same service or version won the race.
            throw Errors::conflict($in->fromApp() ? self::APP_CANNOT_ACCEPT : 'This proposal was accepted in the meantime. Reload it.');
        }
    }

    private function record(string $proposalId, DecisionInput $in): CustomerDecision
    {
        $app = $in->fromApp();
        $p = Proposal::query()->whereKey($proposalId)->lockForUpdate()->first() ?? throw new HttpException(404, Proposal::NOT_FOUND);
        $event = Event::query()->findOrFail($p->event_id);
        $row = $p->publishedVersion();
        if ($row === null) {
            throw $app ? new HttpException(404, Proposal::NOT_FOUND) : Errors::conflict(self::NOT_PUBLISHED);
        }
        $this->assertCanTake($p, $in);
        if (! $event->isOpen()) {
            throw Errors::conflict(self::EVENT_CANCELLED);
        }

        $customer = $in->customer ?? Customer::query()->findOrFail($event->customer_id);
        $version = $row->content;
        $decisionId = strtolower((string) Str::ulid());
        $kind = $in->kind;
        $message = $in->message !== null && trim($in->message) !== '' ? trim($in->message) : null;
        $accept = null;

        if ($kind === DecisionKind::Viewed) {
            if ($p->status === ProposalStatus::Published) {
                $p->status = ProposalStatus::Viewed;
            }
        } elseif ($kind === DecisionKind::ClarificationRequested || $kind === DecisionKind::ModificationRequested) {
            if ($message === null) {
                throw $app
                    ? Errors::app(['message' => 'Tell us what you would like changed.'])
                    : Errors::invalid(['message' => ['Record what the customer asked.']], 'Record what the customer asked.');
            }
            $target = ProposalStatus::from($kind->value);
            if ($app && ! StateMachine::can($p->status, $target)) {
                throw Errors::conflict(self::APP_CANNOT_CHANGE);
            }
            StateMachine::assert(ProposalStatus::ENTITY, $p->status, $target);
            $p->status = $target;
        } elseif ($kind === DecisionKind::Declined) {
            if ($app && ! StateMachine::can($p->status, ProposalStatus::Declined)) {
                throw Errors::conflict(self::APP_CANNOT_DECLINE);
            }
            StateMachine::assert(ProposalStatus::ENTITY, $p->status, ProposalStatus::Declined);
            $p->status = ProposalStatus::Declined;
        } else {
            $accept = $this->prepareAcceptance($p, $row, $in);
            $kind = $accept['full'] && $p->status !== ProposalStatus::PartiallyAccepted ? DecisionKind::Accepted : DecisionKind::PartiallyAccepted;
        }

        $decision = new CustomerDecision;
        $decision->forceFill([
            'id' => $decisionId,
            'proposal_id' => $p->id,
            'proposal_version' => $row->version,
            'event_id' => $event->id,
            'package_id' => $accept !== null ? $accept['pkg']['id'] : ($in->packageId !== null && $in->packageId !== '' ? mb_substr($in->packageId, 0, 64) : null),
            'kind' => $kind,
            'accepted_line_ids' => $accept !== null ? $accept['lineIds'] : [],
            'selected_optional_ids' => $accept !== null ? $accept['optionalIds'] : [],
            'message' => $message,
            'channel' => $in->channel,
            'channel_detail' => $in->channelDetail,
            'actor_type' => $app ? 'customer' : 'staff',
            'actor_id' => $app ? (string) $in->account?->id : (string) $in->staff?->id,
            'actor_name' => mb_substr($this->actorName($customer, $in), 0, 160),
            'recorded_by_id' => $in->staff?->id,
            'total' => $accept !== null ? $accept['breakdown']['total'] : null,
            'idempotency_key' => $in->idempotencyKey,
        ])->save();

        $executiveId = $event->assigned_executive_id;
        $staffActor = $in->staff;
        if ($kind === DecisionKind::ClarificationRequested || $kind === DecisionKind::ModificationRequested) {
            $question = $kind === DecisionKind::ClarificationRequested;
            $this->tasks->open(
                "proposal-request:{$p->id}:{$decisionId}",
                ($question ? 'Answer customer question' : 'Prepare proposal changes').": {$p->reference}",
                $message,
                $event->id,
                ['type' => 'proposal', 'id' => $p->id, 'label' => $p->reference],
                $executiveId,
                Priority::High,
                12,
            );
            if ($executiveId !== null) {
                Outbox::toUsers(ProposalEffects::CUSTOMER_CLARIFICATION, [$executiveId], ($question ? 'Customer question' : 'Customer change request').": {$p->reference}", (string) $message, "/app/proposals/{$p->id}", "cust-req:{$decisionId}", $staffActor, ['proposalId' => $p->id, 'eventId' => $event->id]);
            }
        } elseif ($kind === DecisionKind::Declined) {
            $this->tasks->complete("followup-proposal:{$p->id}", 'Customer declined');
            if ($executiveId !== null) {
                Outbox::toUsers(ProposalEffects::CUSTOMER_CLARIFICATION, [$executiveId], "Customer declined {$p->reference}", $message ?? '', "/app/proposals/{$p->id}", "declined:{$decisionId}", $staffActor, ['proposalId' => $p->id, 'eventId' => $event->id]);
            }
        } elseif ($accept !== null) {
            $this->writeAcceptedLines($p, $row, $event, $decision, $accept, $customer, $in);

            $acceptedSoFar = [];
            $decisions = CustomerDecision::query()->where('proposal_id', $p->id)->whereIn('kind', [DecisionKind::Accepted->value, DecisionKind::PartiallyAccepted->value])->get();
            foreach ($decisions as $d) {
                foreach ($d->accepted_line_ids as $lineId) {
                    $acceptedSoFar[$lineId] = true;
                }
            }
            $all = true;
            foreach ($accept['pkg']['lines'] as $l) {
                if (! isset($acceptedSoFar[(string) $l['id']])) {
                    $all = false;
                }
            }
            // Direct set (spec § 2.3: accept outcome computed).
            $p->status = $all ? ProposalStatus::Accepted : ProposalStatus::PartiallyAccepted;

            $this->tasks->complete("followup-proposal:{$p->id}", 'Customer accepted');
            $recipients = PermissionHolders::activeInternalUserIds('bookings.confirm');
            if ($executiveId !== null) {
                array_unshift($recipients, $executiveId);
            }
            $n = count($accept['lineIds']);
            Outbox::toUsers(ProposalEffects::CUSTOMER_ACCEPTED, $recipients, "Customer accepted {$p->reference}", "{$n} service(s) · ".Money::formatInr($accept['breakdown']['total']).'. Confirm the bookings.', "/app/events/{$event->id}", "accepted:{$decisionId}", $staffActor, ['proposalId' => $p->id, 'eventId' => $event->id]);
        }

        $p->updated_at = Carbon::now();
        $p->save();

        $this->activity($p, $row, $event, $decision, $customer, $in, $accept);
        Audit::record("proposal.customer_{$kind->value}", $p, after: [
            'version' => $row->version,
            'lines' => $decision->accepted_line_ids,
            'channel' => $in->channel->value,
        ], entityLabel: $p->reference);

        $this->status->refresh($event);

        return $decision;
    }

    private function assertCanTake(Proposal $p, DecisionInput $in): void
    {
        $status = $p->status;
        $accepting = $in->kind->isAcceptance();
        $allowed = ProposalStatus::liveValues();
        if ($accepting) {
            $allowed[] = ProposalStatus::PartiallyAccepted->value;
        }
        if (in_array($status->value, $allowed, true)) {
            return;
        }
        if (! $in->fromApp()) {
            throw Errors::conflict('The proposal is '.str_replace('_', ' ', $status->value).' and cannot take this decision.');
        }
        if (in_array($status->value, ProposalStatus::workingValues(), true)) {
            throw Errors::conflict(self::APP_BEING_UPDATED);
        }
        if ($status === ProposalStatus::Expired) {
            throw Errors::conflict(self::APP_EXPIRED);
        }

        throw Errors::conflict(match (true) {
            $accepting => self::APP_CANNOT_ACCEPT,
            $in->kind === DecisionKind::Declined => self::APP_CANNOT_DECLINE,
            default => self::APP_CANNOT_CHANGE,
        });
    }

    /**
     * Validates an acceptance against the published version (spec § 4.6 step 6).
     *
     * @return array{pkg: array<string, mixed>, lines: list<array<string, mixed>>, lineIds: list<string>, optionalIds: list<string>, full: bool, breakdown: array<string, mixed>}
     */
    private function prepareAcceptance(Proposal $p, ProposalVersion $row, DecisionInput $in): array
    {
        $app = $in->fromApp();
        $version = $row->content;
        $pkg = null;
        foreach ((array) ($version['packages'] ?? []) as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === (string) $in->packageId) {
                /** @var array<string, mixed> $candidate */
                $pkg = $candidate;
            }
        }
        if ($pkg === null || $in->packageId === null || $in->packageId === '') {
            throw $app
                ? Errors::app(['packageId' => 'Choose a package.'])
                : Errors::invalid(['packageId' => ['Choose the package the customer accepted.']], 'Choose the package the customer accepted.');
        }
        if ($p->status === ProposalStatus::PartiallyAccepted) {
            $previous = CustomerDecision::query()->where('proposal_id', $p->id)
                ->whereIn('kind', [DecisionKind::Accepted->value, DecisionKind::PartiallyAccepted->value])
                ->orderBy('created_at')->orderBy('id')->value('package_id');
            if ($previous !== null && $previous !== $pkg['id']) {
                throw Errors::invalid(['packageId' => ['Choose the package you already accepted.']], 'Choose the package you already accepted.');
            }
        }

        /** @var list<array<string, mixed>> $all */
        $all = array_values(array_filter((array) ($pkg['lines'] ?? []), 'is_array'));
        $wanted = $in->lineIds === [] ? array_map(fn (array $l): string => (string) $l['id'], $all) : $in->lineIds;
        $lines = array_values(array_filter($all, fn (array $l): bool => in_array((string) $l['id'], $wanted, true)));
        if ($lines === []) {
            throw Errors::invalid(['lineIds' => ['Select at least one service.']], 'Select at least one service.');
        }
        $full = count($lines) === count($all);
        if (! $full && ! ($version['allowPartialAcceptance'] ?? false)) {
            $msg = $app ? 'This proposal must be accepted as a whole.' : 'This proposal must be accepted as a whole package.';
            throw Errors::invalid(['lineIds' => [$msg]], $msg);
        }

        $optionalIds = array_values(array_unique($in->optionalIds));
        $known = [];
        foreach ((array) ($pkg['optional'] ?? []) as $o) {
            $known[(string) ($o['id'] ?? '')] = true;
        }
        $bad = [];
        foreach ($optionalIds as $oid) {
            $linked = false;
            foreach ($lines as $l) {
                if (str_starts_with($oid, $l['id'].':')) {
                    $linked = true;
                }
            }
            if (! isset($known[$oid]) || ! $linked) {
                $bad[] = $oid;
            }
        }
        if ($bad !== []) {
            throw Errors::make(422, 'An optional extra does not belong to an accepted service in this package.', ['optionalIds' => $bad]);
        }

        foreach ($lines as $l) {
            $title = (string) ($l['title'] ?? '');
            $srId = (string) ($l['serviceRequestId'] ?? '');
            if (AcceptedLine::query()->where('service_request_id', $srId)->whereNull('released_at')->exists()) {
                throw Errors::conflict($app
                    ? 'You have already chosen an option for '.CatalogNames::service((string) ($l['serviceCategoryId'] ?? '')).'.'
                    : "{$title}: this service is already accepted.");
            }
            $q = Quotation::query()->find((string) ($l['quotationId'] ?? ''));
            if ($q === null || in_array($q->status, [QuotationStatus::Withdrawn, QuotationStatus::Rejected], true)) {
                throw Errors::conflict("{$title}: the partner quotation is no longer available.");
            }
            if (ServiceRequest::query()->whereKey($srId)->whereNotNull('cancelled_at')->exists()) {
                throw Errors::conflict("{$title}: the service was cancelled.");
            }
        }

        $lineIds = array_map(fn (array $l): string => (string) $l['id'], $lines);

        return [
            'pkg' => $pkg,
            'lines' => $lines,
            'lineIds' => $lineIds,
            'optionalIds' => $optionalIds,
            'full' => $full,
            'breakdown' => ProposalCalculator::calculatePackage($pkg, $version, $lineIds, $optionalIds),
        ];
    }

    /**
     * @param  array{pkg: array<string, mixed>, lines: list<array<string, mixed>>, lineIds: list<string>, optionalIds: list<string>, full: bool, breakdown: array<string, mixed>}  $accept
     */
    private function writeAcceptedLines(Proposal $p, ProposalVersion $row, Event $event, CustomerDecision $decision, array $accept, Customer $customer, DecisionInput $in): void
    {
        $byId = [];
        foreach ($accept['lines'] as $l) {
            $byId[(string) $l['id']] = $l;
        }
        $figures = ProposalCalculator::acceptedLines($accept['pkg'], $row->content, $accept['lineIds'], $accept['optionalIds']);
        $services = CatalogNames::services(array_map(fn (array $l): string => (string) ($l['serviceCategoryId'] ?? ''), $accept['lines']));
        /** @var array<string, string> $partners */
        $partners = ServicePartner::query()->whereIn('id', array_map(fn (array $l): string => (string) ($l['partnerId'] ?? ''), $accept['lines']))->pluck('business_name', 'id')->all();
        [$actorKind, $actorId, $actorName] = $this->activityActor($customer, $in);

        foreach ($figures as $f) {
            $l = $byId[$f['lineId']];
            $q = Quotation::query()->findOrFail((string) $l['quotationId']);
            $line = new AcceptedLine;
            $line->forceFill([
                'decision_id' => $decision->id,
                'proposal_id' => $p->id,
                'proposal_version' => $row->version,
                'package_id' => (string) $accept['pkg']['id'],
                'line_id' => $f['lineId'],
                'event_id' => $event->id,
                'service_request_id' => (string) $l['serviceRequestId'],
                'service_category_id' => (string) $l['serviceCategoryId'],
                'partner_id' => (string) $l['partnerId'],
                'quotation_id' => $q->id,
                'quotation_version' => (int) $l['quotationVersion'],
                'title' => mb_substr((string) $l['title'], 0, 255),
                'line_payable' => $f['linePayable'],
                'optional_ids' => $f['optionalIds'],
                'extras_amount' => $f['extrasAmount'],
                'agreed_amount' => $f['agreedAmount'],
                'partner_payable' => $f['partnerPayable'],
                'commission' => $f['commission'],
                'advance_amount' => $f['advanceAmount'],
            ])->save();

            SupersedeCompetingQuotations::handle((string) $l['serviceRequestId'], $q->id);

            $service = $services[(string) $l['serviceCategoryId']] ?? (string) $l['serviceCategoryId'];
            $this->tasks->open(
                "confirm-booking:{$line->id}",
                "Reconfirm partner and confirm booking: {$service}",
                $service.' · '.($partners[(string) $l['partnerId']] ?? ''),
                $event->id,
                ['type' => 'accepted_line', 'id' => $line->id, 'label' => $p->reference],
                $event->assigned_executive_id,
                Priority::High,
                24,
            );
            ProposalEffects::activity($event->id, 'accepted_line', $line->id, 'Acceptance recorded — confirmation pending', $line->title.' · '.Money::formatInr($f['agreedAmount']), $actorKind, $actorId, $actorName, internal: false);
            Audit::record('proposal.line_accepted', $line, after: [
                'proposal' => $p->reference,
                'version' => $row->version,
                'quotation' => $q->reference,
                'quotationVersion' => (int) $l['quotationVersion'],
                'agreedAmount' => $f['agreedAmount'],
            ], entityLabel: $p->reference);
        }
    }

    /**
     * @param  array{pkg: array<string, mixed>, lines: list<array<string, mixed>>, lineIds: list<string>, optionalIds: list<string>, full: bool, breakdown: array<string, mixed>}|null  $accept
     */
    private function activity(Proposal $p, ProposalVersion $row, Event $event, CustomerDecision $decision, Customer $customer, DecisionInput $in, ?array $accept): void
    {
        $kind = $decision->kind;
        [$actorKind, $actorId, $actorName] = $this->activityActor($customer, $in);

        if (! $in->fromApp()) {
            $title = 'Customer '.str_replace('_', ' ', $kind->value)." {$p->reference} v{$row->version}";
            $detail = implode(' · ', array_filter([$decision->message, 'Recorded by '.$in->staff?->name], fn (?string $s): bool => $s !== null && $s !== ''));
        } else {
            if ($kind === DecisionKind::Viewed) {
                return; // Addition: no activity for views (decision 10).
            }
            [$title, $detail] = match ($kind) {
                DecisionKind::Accepted, DecisionKind::PartiallyAccepted => [
                    $kind === DecisionKind::Accepted ? 'Proposal accepted' : 'Part of a proposal accepted',
                    (string) ($accept['pkg']['name'] ?? '').' · '.count($decision->accepted_line_ids).' service(s) · '.Money::formatInr((int) $decision->total),
                ],
                DecisionKind::Declined => ['Proposal declined', $decision->message],
                default => ['Changes requested', $decision->message],
            };
        }

        ProposalEffects::activity($event->id, 'decision', $decision->id, $title, $detail === '' ? null : $detail, $actorKind, $actorId, $actorName, internal: false);
    }

    /** @return array{0: string, 1: string|null, 2: string} */
    private function activityActor(Customer $customer, DecisionInput $in): array
    {
        return ['customer', $customer->id, $this->actorName($customer, $in)];
    }

    private function actorName(Customer $customer, DecisionInput $in): string
    {
        $name = $customer->name !== '' ? $customer->name : 'Customer';

        return $in->fromApp() ? $name : "{$name} via {$in->staff?->name}";
    }
}
