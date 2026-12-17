<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Http\App;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;

/**
 * `/app` proposal shapes (M2 spec § 4.7): `AppProposal` = the stored customer
 * snapshot (§ 6 allow-list) of the latest published version plus live fields,
 * and `AppDecision`. Nothing internal is read from the proposal row besides
 * its status.
 */
final class AppProposalPresenter
{
    /**
     * @param  iterable<CustomerDecision>|null  $decisions  the proposal's decisions (loaded when null)
     * @return array<string, mixed>
     */
    public static function proposal(Proposal $p, ProposalVersion $row, ?iterable $decisions = null, ?string $today = null): array
    {
        $today ??= BusinessDate::today();
        $decisions ??= CustomerDecision::query()->where('proposal_id', $p->id)->orderBy('created_at')->orderBy('id')->get();
        $snapshot = $row->customer_snapshot;
        $validUntil = (string) ($snapshot['validUntil'] ?? $row->valid_until->toDateString());
        $live = $p->status->isLive();
        $pastValidity = $validUntil < $today;

        $packageId = null;
        $lineIds = [];
        $optionalIds = [];
        foreach ($decisions as $d) {
            if (! $d->kind->isAcceptance()) {
                continue;
            }
            $packageId ??= $d->package_id;
            foreach ($d->accepted_line_ids as $id) {
                $lineIds[$id] = true;
            }
            foreach ($d->selected_optional_ids as $id) {
                $optionalIds[$id] = true;
            }
        }

        return [
            ...$snapshot,
            'status' => self::status($p->status, $live && $pastValidity),
            'acceptedPackageId' => $packageId,
            'acceptedLineIds' => array_keys($lineIds),
            'selectedOptionalIds' => array_keys($optionalIds),
            'canRespond' => $live && ! $pastValidity,
            'expired' => $p->status === ProposalStatus::Expired || ($live && $pastValidity),
        ];
    }

    /** App status code (snake_case; MOBILE_APP_INTEGRATION row 9, decision 7). */
    public static function status(ProposalStatus $status, bool $overdue = false): string
    {
        if ($overdue) {
            return 'expired';
        }

        return match ($status) {
            ProposalStatus::Published, ProposalStatus::Viewed => 'published',
            ProposalStatus::ClarificationRequested, ProposalStatus::ModificationRequested,
            ProposalStatus::Draft, ProposalStatus::PendingApproval, ProposalStatus::Approved => 'changes_requested',
            default => $status->value,
        };
    }

    /** @return array<string, mixed> */
    public static function decision(CustomerDecision $d): array
    {
        return [
            'id' => $d->id,
            'proposalId' => $d->proposal_id,
            'proposalVersion' => $d->proposal_version,
            'kind' => $d->kind->appKind(),
            'packageId' => $d->package_id,
            'lineIds' => $d->accepted_line_ids,
            'optionalIds' => $d->selected_optional_ids,
            'message' => $d->message,
            'at' => $d->created_at->toIso8601ZuluString(),
        ];
    }
}
