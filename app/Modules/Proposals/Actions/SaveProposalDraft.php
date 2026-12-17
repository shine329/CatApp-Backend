<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\ProposalDraft;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Support\ProposalAccess;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\ActivePricing;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Money\QuotationCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /admin/proposals/{id}/draft` (mock `saveProposalDraft`, spec § 4.5).
 * Line money is recomputed from the server's records — client prices and
 * payables are never trusted: partner payable and (when the pricing is for
 * the line's version) customer price from the active pricing decision, tax
 * from the quotation version, partner and service from the quotation.
 * Version header optional (decision 2).
 */
final class SaveProposalDraft
{
    public const NOT_DRAFT = 'Only drafts can be edited. Use “Revise” to start a new version.';

    public const FOREIGN_QUOTATION = 'A selected quotation does not belong to this event.';

    public function __construct(private readonly ProposalAccess $access) {}

    public function __invoke(Request $request, string $id, User $actor): Proposal
    {
        return DB::transaction(function () use ($request, $id, $actor): Proposal {
            [$p] = $this->access->findOrFail($id, $actor, lock: true);
            VersionCheck::assert($request, $p);
            if ($p->status !== ProposalStatus::Draft) {
                throw Errors::conflict(self::NOT_DRAFT);
            }

            $draft = ProposalDraft::normalize($request->input('draft'));
            $lineCount = 0;
            foreach ($draft['packages'] as $pi => $pkg) {
                $seen = [];
                foreach ($pkg['lines'] as $li => $l) {
                    $q = strlen($l['quotationId']) === 26 ? Quotation::query()->find(strtolower($l['quotationId'])) : null;
                    if ($q === null || $q->event_id !== $p->event_id) {
                        throw Errors::make(422, self::FOREIGN_QUOTATION);
                    }
                    // Addition: the service comes from the quotation, never the client.
                    if (isset($seen[$q->service_request_id])) {
                        throw Errors::make(422, "{$pkg['name']}: the same service is included twice.");
                    }
                    $seen[$q->service_request_id] = true;
                    $v = $q->versionRow($l['quotationVersion']);
                    if ($v === null) {
                        throw Errors::make(422, "Version {$l['quotationVersion']} of {$q->reference} does not exist.");
                    }
                    $pr = ActivePricing::for($q);
                    $payable = $v->total;
                    $price = $l['customerAmount'];
                    if ($pr !== null && $pr->quotation_version === $v->version) {
                        $payable = $pr->partner_payable;
                        $price = $pr->customer_price;
                    }
                    $draft['packages'][$pi]['lines'][$li] = [
                        ...$l,
                        'quotationId' => $q->id,
                        'serviceRequestId' => $q->service_request_id,
                        'serviceCategoryId' => $q->service_category_id,
                        'partnerId' => $q->partner_id,
                        'partnerPayable' => $payable,
                        'customerAmount' => $price,
                        'taxIncluded' => QuotationCalculator::calculate($v->content)['taxTotal'],
                    ];
                    $lineCount++;
                }
            }

            $optionalErrors = [];
            foreach ($draft['packages'] as $pkg) {
                $lineIds = array_column($pkg['lines'], 'id');
                foreach ($pkg['optional'] as $o) {
                    $linked = false;
                    foreach ($lineIds as $lineId) {
                        if (str_starts_with($o['id'], $lineId.':')) {
                            $linked = true;
                            break;
                        }
                    }
                    if (! $linked) {
                        $optionalErrors[] = "{$pkg['name']}: optional extra “{$o['title']}” is not linked to a service in this package.";
                    }
                }
            }
            if ($optionalErrors !== []) {
                throw Errors::make(422, implode(' ', $optionalErrors), ['optional' => $optionalErrors]);
            }

            $current = $p->draft;
            $p->draft = [
                ...$draft,
                'version' => $current['version'] ?? $p->draft_version,
                'createdById' => $current['createdById'] ?? null,
                'createdByName' => $current['createdByName'] ?? '',
                'createdAt' => $current['createdAt'] ?? null,
            ];
            $p->save();

            Audit::record('proposal.draft_saved', $p, after: ['packages' => count($draft['packages']), 'lines' => $lineCount], entityLabel: $p->reference);

            return $p;
        });
    }
}
