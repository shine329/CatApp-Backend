<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `sourcing:expire-invitations` (mock `expireOverdueInvitations`, M2 spec
 * § 7.5): invitations still `sent`, `viewed` or `accepted` whose deadline
 * plus the grace period (`catapp.sourcing.invitation.expiry_grace_hours`,
 * 72 h) has passed become `expired` (direct, no machine check). Each gets an
 * internal system activity entry and audit `invitation.expired`; affected
 * events are recomputed. One short transaction per invitation.
 */
final class ExpireOverdueInvitations
{
    public function __construct(private readonly EventStatusRefresher $status) {}

    /** @return int number of invitations expired */
    public function __invoke(): int
    {
        $cutoff = Carbon::now()->subHours(self::graceHours());
        $ids = QuotationRequest::query()
            ->whereIn('status', InvitationStatus::expirableValues())
            ->whereNotNull('deadline')
            ->where('deadline', '<', $cutoff)
            ->orderBy('deadline')
            ->pluck('id');

        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id, $cutoff): int {
                $inv = QuotationRequest::query()->whereKey($id)->lockForUpdate()->first();
                if ($inv === null || ! in_array($inv->status->value, InvitationStatus::expirableValues(), true)
                    || $inv->deadline === null || ! $inv->deadline->lessThan($cutoff)) {
                    return 0;
                }
                $inv->status = InvitationStatus::Expired;
                $inv->save();

                $name = InvitationAccess::businessName($inv->partner_id);
                EventActivity::record($inv->event_id, 'invitation', $inv->id, "Quotation request expired: {$name}", null, ActivityActor::system());
                Audit::record('invitation.expired', $inv, after: ['deadline' => $inv->deadline->toIso8601ZuluString()], entityLabel: InvitationAccess::partnerReference($inv->partner_id));

                $event = Event::query()->find($inv->event_id);
                if ($event !== null) {
                    $this->status->refresh($event);
                }

                return 1;
            });
        }

        return $count;
    }

    public static function graceHours(): int
    {
        $hours = config('catapp.sourcing.invitation.expiry_grace_hours', 72);

        return is_numeric($hours) ? (int) $hours : 72;
    }
}
