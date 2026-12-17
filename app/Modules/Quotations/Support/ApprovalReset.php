<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Support\AutoTasks;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use Illuminate\Support\Carbon;

/**
 * A new version of an approved quotation needs fresh approval (mock
 * `partnerSubmit`; spec § 4.3/§ 4.4): `approved_version` is cleared and the
 * active and pending pricing decisions are replaced. Pending override tasks
 * are closed with them (addition). The caller saves the quotation.
 */
final class ApprovalReset
{
    public static function apply(Quotation $q, AutoTasks $tasks, string $note): void
    {
        $q->approved_version = null;

        $open = PricingDecision::query()
            ->where('quotation_id', $q->id)
            ->whereIn('status', [PricingStatus::Active->value, PricingStatus::PendingApproval->value])
            ->get();
        foreach ($open as $p) {
            if ($p->status === PricingStatus::PendingApproval) {
                $tasks->complete("override:{$p->id}", $note);
            }
            $p->status = PricingStatus::Replaced;
            $p->updated_at = Carbon::now();
            $p->save();
        }
    }
}
