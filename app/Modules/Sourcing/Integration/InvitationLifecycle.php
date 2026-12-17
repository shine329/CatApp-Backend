<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Integration;

use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the Events module's M1 actions do to invitations (M2 spec § 7.6).
 * Every method runs inside the caller's transaction; the caller recomputes
 * the event status.
 */
final class InvitationLifecycle
{
    /** Statuses whose partners hear about requirement changes (mock `bumpRequirementRevision`). */
    private const NOTIFY_ON_CHANGE = ['sent', 'viewed', 'accepted', 'clarification_requested', 'quoted'];

    /** Event cancelled: open invitations → `withdrawn_by_admin`, without notifying partners (mock). */
    public static function eventCancelled(string $eventId, string $reason): void
    {
        foreach (self::open(QuotationRequest::query()->where('event_id', $eventId)) as $inv) {
            self::withdraw($inv, $reason);
        }
    }

    /** Service cancelled: open invitations → `withdrawn_by_admin`, and each partner is told. */
    public static function serviceRequestCancelled(ServiceRequest $sr, string $reason, ?User $actor): void
    {
        foreach (self::open(QuotationRequest::query()->where('service_request_id', $sr->id)) as $inv) {
            self::withdraw($inv, $reason);
            Outbox::toUsers(
                SourcingOutbox::QUOTATION_REQUEST,
                InvitationAccess::partnerUsers($inv->partner_id),
                'Request withdrawn: '.($sr->reference ?? ''),
                'The customer no longer needs this service.',
                "/partner/requests/{$inv->id}",
                "withdrawn:{$inv->id}",
                $actor,
                ['invitationId' => $inv->id],
            );
        }
    }

    /**
     * Material requirement change: every active user of each partner with a
     * live or quoted invitation for the service request is told.
     */
    public static function requirementsChanged(ServiceRequest $sr, string $reason, int $revision, ?User $actor): void
    {
        $invitations = QuotationRequest::query()
            ->where('service_request_id', $sr->id)
            ->whereIn('status', self::NOTIFY_ON_CHANGE)
            ->orderBy('sent_at')->orderBy('id')
            ->get();
        foreach ($invitations as $inv) {
            foreach (InvitationAccess::partnerUsers($inv->partner_id) as $userId) {
                Outbox::toUsers(
                    SourcingOutbox::QUOTATION_REQUEST,
                    [$userId],
                    'Requirements changed: '.($sr->reference ?? ''),
                    "{$reason}. Please review and revise your quotation if needed.",
                    "/partner/requests/{$inv->id}",
                    "req-change:{$sr->id}:{$revision}:{$userId}",
                    $actor,
                    ['invitationId' => $inv->id, 'serviceRequestId' => $sr->id],
                );
            }
        }
    }

    /**
     * @param  Builder<QuotationRequest>  $query
     * @return iterable<QuotationRequest>
     */
    private static function open(Builder $query): iterable
    {
        return $query->whereIn('status', InvitationStatus::openValues())->orderBy('sent_at')->orderBy('id')->lockForUpdate()->get();
    }

    private static function withdraw(QuotationRequest $inv, string $reason): void
    {
        $inv->status = InvitationStatus::WithdrawnByAdmin;
        $inv->withdrawn_reason = $reason;
        $inv->save();
    }
}
