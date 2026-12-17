<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\ProposalDraft;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Support\ProposalFacts;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\ActivePricing;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * `POST /admin/events/{eventId}/proposals` (mock `createProposal`, spec § 4.5):
 * a draft with the default texts and, when any service has approved
 * quotations, an "Essential" package with the lowest-priced option per
 * service, priced from the server's pricing decisions.
 */
final class CreateProposal
{
    public const CANCELLED = 'The event is cancelled.';

    public const CLOSED = 'Closed or cancelled events cannot be changed.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $eventId, User $actor): Proposal
    {
        return DB::transaction(function () use ($eventId, $actor): Proposal {
            $event = $this->visibility->findOrFail($eventId, $actor, lock: true);
            if ($event->cancelled_at !== null) {
                throw Errors::conflict(self::CANCELLED);
            }
            if ($event->closed_at !== null || $event->is_draft) {
                throw Errors::conflict(self::CLOSED);
            }

            $draft = ProposalDraft::empty(1, $event->name, $actor);
            $package = $this->prefill($event);
            if ($package !== null) {
                $draft['packages'][] = $package;
            }

            $p = new Proposal;
            $p->reference = ReferenceNumbers::next('PRP');
            $p->event_id = $event->id;
            $p->status = ProposalStatus::Draft;
            $p->draft = $draft;
            $p->draft_version = 1;
            $p->save();

            EventActivity::record($event->id, 'proposal', $p->id, "Proposal {$p->reference} drafted", null, ActivityActor::staff($actor));
            Audit::record('proposal.created', $p, entityLabel: $p->reference);
            $this->tasks->complete("create-proposal:{$event->id}");
            $this->status->refresh($event);

            return $p->refresh();
        });
    }

    /** @return array<string, mixed>|null */
    private function prefill(Event $event): ?array
    {
        $options = array_values(array_filter(ProposalFacts::builderOptions($event, true), fn (array $o): bool => $o['quotations'] !== []));
        if ($options === []) {
            return null;
        }

        $lines = [];
        $complimentary = [];
        foreach ($options as $o) {
            $quotes = $o['quotations'];
            usort($quotes, fn (array $a, array $b): int => $a['customerPrice'] <=> $b['customerPrice']);
            $best = $quotes[0];
            $q = Quotation::query()->whereKey($best['quotationId'])->firstOrFail();
            $pr = ActivePricing::for($q);
            $lines[] = [
                'id' => self::id(),
                'serviceRequestId' => $o['serviceRequestId'],
                'serviceCategoryId' => $o['serviceCategoryId'],
                'quotationId' => $best['quotationId'],
                'quotationVersion' => $best['version'],
                'partnerId' => $best['partnerId'],
                'title' => "{$o['serviceName']} — {$best['partnerName']}",
                'description' => $best['packageName'],
                'inclusions' => $best['inclusions'],
                'customerAmount' => $pr !== null ? $pr->customer_price : $best['customerPrice'],
                'partnerPayable' => $pr !== null ? $pr->partner_payable : $best['partnerPayable'],
                'taxIncluded' => $best['taxIncluded'],
            ];
            foreach ($best['complimentary'] as $c) {
                $complimentary[] = ['id' => self::id(), ...$c];
            }
        }

        return [
            'id' => self::id(),
            'tier' => 'essential',
            'name' => 'Essential',
            'summary' => 'Recommended combination of approved partners.',
            'lines' => $lines,
            'discount' => null,
            'complimentary' => $complimentary,
            'optional' => [],
            'recommended' => true,
        ];
    }

    private static function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
