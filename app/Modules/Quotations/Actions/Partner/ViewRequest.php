<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Support\PartnerRequestViews;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `GET /partner/requests/{id}` (mock `partnerRequestDetail`, spec § 4.3):
 * a `sent` request becomes `viewed`; the view reports `requirementsChanged`
 * and only afterwards the latest requirement revision is marked as seen.
 * Any change writes one activity entry "{businessName} viewed the request".
 * No status recompute (the status class is unchanged).
 *
 * @return array<string, mixed> `PartnerRequestView`
 */
final class ViewRequest
{
    /** @return array<string, mixed> */
    public function __invoke(string $id, User $actor): array
    {
        $partner = PartnerScope::partner($actor);

        return DB::transaction(function () use ($id, $actor, $partner): array {
            $inv = PartnerScope::invitation($id, $actor, lock: true);
            $changed = false;
            if ($inv->status === InvitationStatus::Sent) {
                $inv->status = InvitationStatus::Viewed;
                $inv->viewed_at = Carbon::now();
                $changed = true;
            }
            if ($changed) {
                $inv->save();
            }

            $view = PartnerRequestViews::one($inv);

            $latest = PartnerRequestViews::latestRevision($inv->service_request_id);
            if ($inv->requirement_version_seen < $latest) {
                $inv->requirement_version_seen = $latest;
                $inv->save();
                $changed = true;
            }

            if ($changed) {
                QuotationActivity::partner($inv->event_id, 'invitation', $inv->id, "{$partner->business_name} viewed the request", null, $actor, $partner);
            }

            return $view;
        });
    }
}
