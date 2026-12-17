<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequestFollowUp;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/invitations/{id}/follow-up` `{note}` (mock
 * `followUpInvitation`, M2 spec § 4.2). A closed invitation (declined,
 * withdrawn, expired, quoted) → 409 (addition). Appends a follow-up, sends
 * the partner a reminder (outbox `quotation_request`), internal activity,
 * audit `invitation.followed_up`.
 */
final class FollowUpInvitation
{
    public const CLOSED = 'This request is closed.';

    private const CLOSED_STATUSES = [
        InvitationStatus::Declined, InvitationStatus::WithdrawnByAdmin, InvitationStatus::Expired, InvitationStatus::Quoted,
    ];

    public function __construct(private readonly InvitationAccess $access) {}

    public function __invoke(string $id, mixed $note, User $actor): void
    {
        $this->access->findOrFail($id, $actor);
        if ($note !== null && ! is_string($note)) {
            throw Errors::invalid(['note' => ['Enter text']]);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 2000) {
            throw Errors::invalid(['note' => ['Use at most 2000 characters']]);
        }

        DB::transaction(function () use ($id, $note, $actor): void {
            [$inv, $event] = $this->access->findOrFail($id, $actor, lock: true);
            if (in_array($inv->status, self::CLOSED_STATUSES, true)) {
                throw Errors::conflict(self::CLOSED);
            }

            $followUp = new QuotationRequestFollowUp;
            $followUp->quotation_request_id = $inv->id;
            $followUp->by_id = $actor->id;
            $followUp->note = $note !== '' ? $note : null;
            $followUp->created_at = Carbon::now();
            $followUp->save();
            // Its view (followUps) changed: bump the version even within the same second.
            $inv->forceFill(['version' => $inv->version + 1])->save();
            $count = QuotationRequestFollowUp::query()->where('quotation_request_id', $inv->id)->count();

            $name = InvitationAccess::businessName($inv->partner_id);
            Outbox::toUsers(
                SourcingOutbox::QUOTATION_REQUEST,
                InvitationAccess::partnerUsers($inv->partner_id),
                'Reminder: quotation request',
                $note !== '' ? $note : 'CatApp is waiting for your quotation.',
                "/partner/requests/{$inv->id}",
                "followup:{$inv->id}:{$count}",
                $actor,
                ['invitationId' => $inv->id],
            );
            EventActivity::record($event->id, 'invitation', $inv->id, "Followed up with {$name}", $note !== '' ? $note : null, ActivityActor::staff($actor));
            Audit::record('invitation.followed_up', $inv, after: ['note' => $note !== '' ? $note : null], entityLabel: InvitationAccess::partnerReference($inv->partner_id));
        });
    }
}
