<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\CustomerSnapshot;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Proposals\Support\ProposalEffects;
use App\Modules\Proposals\Support\ProposalFacts;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/proposals/{id}/publish` (mock `publishProposal`, spec § 4.5;
 * `idempotent:required` on the route). Writes the immutable published
 * version with its customer snapshot (§ 6), supersedes the event's other
 * live proposals that share a service, and tells the customer.
 */
final class PublishProposal
{
    public const CANCELLED = 'The event is cancelled.';

    public function __construct(
        private readonly ProposalAccess $access,
        private readonly AutoTasks $tasks,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, User $actor): Proposal
    {
        return DB::transaction(function () use ($id, $actor): Proposal {
            [$p, $event] = $this->access->findOrFail($id, $actor, lock: true);
            StateMachine::assert(ProposalStatus::ENTITY, $p->status, ProposalStatus::Published);
            if (! $event->isOpen()) {
                throw Errors::conflict(self::CANCELLED);
            }
            $errors = ProposalFacts::errors($p->draft);
            if ($errors !== []) {
                throw Errors::make(422, implode(' ', $errors), ['proposal' => $errors]);
            }

            $now = Carbon::now();
            $content = $p->draft;
            $content['publishedAt'] = $now->toIso8601ZuluString();
            $content['publishedById'] = $actor->id;
            $number = (int) ($content['version'] ?? $p->draft_version);

            $srIds = [];
            $pins = [];
            foreach ((array) ($content['packages'] ?? []) as $pkg) {
                foreach ((array) ($pkg['lines'] ?? []) as $l) {
                    $srIds[(string) $l['serviceRequestId']] = true;
                    $pins[] = "{$l['quotationId']}@v{$l['quotationVersion']}";
                }
            }
            $srIds = array_keys($srIds);

            $row = new ProposalVersion;
            $row->forceFill([
                'proposal_id' => $p->id,
                'version' => $number,
                'content' => $content,
                'customer_snapshot' => CustomerSnapshot::build($content, $event, $p),
                'service_request_ids' => $srIds,
                'valid_until' => (string) $content['validUntil'],
                'published_at' => $now,
                'published_by_id' => $actor->id,
            ])->save();

            $p->published_version = $number;
            $p->status = ProposalStatus::Published;
            $p->save();

            $this->supersedeOthers($p, $srIds, $actor);

            $packages = count((array) ($content['packages'] ?? []));
            EventActivity::record($event->id, 'proposal', $p->id, "Proposal {$p->reference} v{$number} published to the customer", "{$packages} package(s), valid until {$content['validUntil']}", ActivityActor::staff($actor), internal: false);
            Audit::record('proposal.published', $p, after: ['version' => $number, 'lines' => $pins], entityLabel: $p->reference);

            if ($event->assigned_executive_id !== null) {
                Outbox::toUsers(ProposalEffects::PROPOSAL_PUBLISHED, [$event->assigned_executive_id], "Proposal published: {$p->reference}", $event->name, "/app/proposals/{$p->id}", "published:{$p->id}:v{$number}", $actor, ['proposalId' => $p->id, 'eventId' => $event->id]);
            }
            Outbox::toCustomer(
                $number > 1 ? ProposalEffects::CUSTOMER_QUOTATION_REVISED : ProposalEffects::CUSTOMER_QUOTATION_PUBLISHED,
                $event->customer_id,
                'Your proposal is ready',
                "{$p->reference} for {$event->name} is ready to review.",
                "/proposals/{$p->id}",
                "published:{$p->id}:v{$number}",
                ['proposalId' => $p->id, 'eventId' => $event->id, 'version' => $number],
            );
            $this->tasks->open(
                "followup-proposal:{$p->id}",
                "Follow up with customer on {$p->reference}",
                $event->name,
                $event->id,
                ['type' => 'proposal', 'id' => $p->id, 'label' => $p->reference],
                $event->assigned_executive_id,
                dueInHours: 48,
            );
            ProposalEffects::completeByPrefix("proposal-request:{$p->id}:", 'Proposal republished');

            $this->status->refresh($event);

            return $p;
        });
    }

    /** @param list<string> $srIds */
    private function supersedeOthers(Proposal $p, array $srIds, User $actor): void
    {
        if ($srIds === []) {
            return;
        }
        $others = Proposal::query()
            ->where('event_id', $p->event_id)
            ->where('id', '<>', $p->id)
            ->whereIn('status', ProposalStatus::liveValues())
            ->whereNotNull('published_version')
            ->lockForUpdate()
            ->get();
        foreach ($others as $other) {
            $row = $other->publishedVersion();
            if ($row === null || array_intersect($row->service_request_ids, $srIds) === []) {
                continue;
            }
            StateMachine::assert(ProposalStatus::ENTITY, $other->status, ProposalStatus::Superseded);
            $other->status = ProposalStatus::Superseded;
            $other->save();
            EventActivity::record($p->event_id, 'proposal', $other->id, "{$other->reference} superseded by {$p->reference}", null, ActivityActor::staff($actor));
            Audit::record('proposal.superseded', $other, after: ['supersededBy' => $p->reference], entityLabel: $other->reference);
        }
    }
}
