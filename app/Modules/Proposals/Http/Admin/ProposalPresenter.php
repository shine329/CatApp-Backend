<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Http\Admin;

use App\Modules\Customers\Http\Admin\UserRef;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Shared\Money\ProposalCalculator;

/**
 * Console proposal shapes (M2 spec § 4.5): `Proposal`, `ProposalSummary`,
 * `CustomerDecision`. Allow-lists, camelCase. Without `internal.finance.view`
 * every line's `partnerPayable` is 0 (console `toCustomerView`).
 */
final class ProposalPresenter
{
    public const AUTO_APPROVAL_NOTE = 'Below approval threshold — approved automatically.';

    /**
     * @param  iterable<ProposalVersion>|null  $versions  published versions (loaded when null)
     * @return array<string, mixed>
     */
    public static function proposal(Proposal $p, bool $seeFinance, ?iterable $versions = null): array
    {
        $versions ??= ProposalVersion::query()->where('proposal_id', $p->id)->orderBy('version')->get();
        $strip = fn (array $v): array => $seeFinance ? $v : self::customerView($v);
        $out = [];
        foreach ($versions as $v) {
            $out[] = $strip($v->content);
        }

        return [
            'id' => $p->id,
            'reference' => $p->reference,
            'eventId' => $p->event_id,
            'status' => $p->status->value,
            'draft' => $strip($p->draft),
            'versions' => $out,
            'publishedVersion' => $p->published_version,
            'approval' => self::approval($p),
            'internalNotes' => $p->internal_notes,
            'createdAt' => $p->created_at?->toIso8601ZuluString(),
            'updatedAt' => $p->updated_at?->toIso8601ZuluString(),
            'version' => $p->version,
        ];
    }

    /**
     * Console `toCustomerView`: the internal version with every line's
     * `partnerPayable` zeroed (staff preview and non-finance staff).
     *
     * @param  array<string, mixed>  $version
     * @return array<string, mixed>
     */
    public static function customerView(array $version): array
    {
        $packages = [];
        foreach ((array) ($version['packages'] ?? []) as $pkg) {
            $lines = [];
            foreach ((array) ($pkg['lines'] ?? []) as $l) {
                $l = (array) $l;
                $l['partnerPayable'] = 0;
                $lines[] = $l;
            }
            $pkg['lines'] = $lines;
            $packages[] = $pkg;
        }
        $version['packages'] = $packages;

        return $version;
    }

    /** @return array<string, mixed>|null */
    public static function approval(Proposal $p): ?array
    {
        if ($p->approval_requested_at === null) {
            return null;
        }
        $auto = $p->approval_decision === 'auto_approved';

        return [
            'requestedAt' => $p->approval_requested_at->toIso8601ZuluString(),
            'requestedById' => $p->approval_requested_by_id,
            'decidedAt' => $p->approval_decided_at?->toIso8601ZuluString(),
            'decidedById' => $auto ? null : $p->approval_decided_by_id,
            'decision' => $auto ? 'approved' : $p->approval_decision,
            'note' => $p->approval_note,
        ];
    }

    /**
     * `ProposalSummary` (mock `proposalSummary`): from the published version
     * when there is one, else the draft.
     *
     * @return array<string, mixed>
     */
    public static function summary(Proposal $p, ?Event $event, ?string $customerName, ?User $executive, ?ProposalVersion $published = null): array
    {
        if ($published === null && $p->published_version !== null) {
            $published = $p->publishedVersion();
        }
        $v = $published !== null ? $published->content : $p->draft;
        $packages = array_values(array_filter((array) ($v['packages'] ?? []), 'is_array'));
        $totals = [];
        $srs = [];
        foreach ($packages as $pkg) {
            $t = ProposalCalculator::calculatePackage($pkg, $v)['total'];
            if ($t > 0) {
                $totals[] = $t;
            }
            foreach ((array) ($pkg['lines'] ?? []) as $l) {
                $srs[(string) ($l['serviceRequestId'] ?? '')] = true;
            }
        }

        return [
            'id' => $p->id,
            'reference' => $p->reference,
            'eventId' => $p->event_id,
            'eventName' => $event !== null ? $event->name : '',
            'customerName' => $customerName ?? '',
            'status' => $p->status->value,
            'publishedVersion' => $p->published_version,
            'draftVersion' => $p->draft_version,
            'packageCount' => count($packages),
            'serviceCount' => count($srs),
            'totalFrom' => $totals === [] ? 0 : min($totals),
            'validUntil' => $v['validUntil'] ?? null,
            'updatedAt' => $p->updated_at?->toIso8601ZuluString(),
            'executive' => UserRef::of($executive),
        ];
    }

    /** @return array<string, mixed> console `CustomerDecision` */
    public static function decision(CustomerDecision $d): array
    {
        return [
            'id' => $d->id,
            'proposalId' => $d->proposal_id,
            'proposalVersion' => $d->proposal_version,
            'eventId' => $d->event_id,
            'packageId' => $d->package_id,
            'kind' => $d->kind->value,
            'acceptedLineIds' => $d->accepted_line_ids,
            'selectedOptionalIds' => $d->selected_optional_ids,
            'message' => $d->message,
            'at' => $d->created_at->toIso8601ZuluString(),
            'channel' => $d->channel->value,
            'recordedById' => $d->recorded_by_id,
            'channelDetail' => $d->channel_detail,
            'simulated' => false,
            'idempotencyKey' => $d->idempotency_key,
        ];
    }
}
