<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Support\InvitationAccess;
use App\Modules\Sourcing\Support\SourcingOutbox;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/invitations/{id}/withdraw` (mock `withdrawInvitation`, M2 spec
 * § 4.2): 404 / access → reason required (422, addition) → machine
 * `→ withdrawn_by_admin` (409). Outbox `quotation_request` to the partner,
 * internal activity, audit `partner.invitation_withdrawn`; recompute.
 */
final class WithdrawInvitation
{
    public const REASON_REQUIRED = 'A reason is required.';

    public function __construct(
        private readonly InvitationAccess $access,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(string $id, mixed $reason, User $actor): void
    {
        $this->access->findOrFail($id, $actor);
        $reason = self::text($reason, 'reason', self::REASON_REQUIRED, 1000);

        DB::transaction(function () use ($id, $reason, $actor): void {
            [$inv, $event] = $this->access->findOrFail($id, $actor, lock: true);
            StateMachine::assert(InvitationStatus::ENTITY, $inv->status, InvitationStatus::WithdrawnByAdmin);

            $inv->status = InvitationStatus::WithdrawnByAdmin;
            $inv->withdrawn_reason = $reason;
            $inv->save();

            $name = InvitationAccess::businessName($inv->partner_id);
            Outbox::toUsers(
                SourcingOutbox::QUOTATION_REQUEST,
                InvitationAccess::partnerUsers($inv->partner_id),
                'Quotation request withdrawn',
                $reason,
                "/partner/requests/{$inv->id}",
                "withdrawn:{$inv->id}",
                $actor,
                ['invitationId' => $inv->id],
            );
            EventActivity::record($event->id, 'invitation', $inv->id, "Request withdrawn from {$name}", $reason, ActivityActor::staff($actor));
            Audit::record('partner.invitation_withdrawn', $inv, reason: $reason, entityLabel: InvitationAccess::partnerReference($inv->partner_id));

            $this->status->refresh($event);
        });
    }

    /** Trimmed required text, 422 `{field: [Required]}` with `$message` when blank. */
    public static function text(mixed $value, string $field, string $message, int $max): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            throw Errors::invalid([$field => ['Required']], $message);
        }
        if (mb_strlen($value) > $max) {
            throw Errors::invalid([$field => ["Use at most {$max} characters"]]);
        }

        return $value;
    }
}
