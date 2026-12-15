<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ConsoleSessions;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\VerificationAction;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\PartnerVerification;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Partners\Support\PartnerActors;
use App\Modules\Partners\Support\PartnerNotifications;
use App\Modules\Partners\Support\PartnerRecipients;
use BackedEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/partners/{id}/verification` `{ action, note? }` (mock
 * `partnerVerification`, spec § 5.3). Rejecting or suspending revokes the
 * sessions of every user of the partner in the same transaction.
 */
final class ApplyVerificationAction
{
    public function __invoke(User $actor, ServicePartner $partner, mixed $action, mixed $note): ServicePartner
    {
        $act = is_string($action) ? VerificationAction::tryFrom($action) : null;
        if ($act === null || $act === VerificationAction::Submitted) {
            HttpError::throw(422, 'Choose a verification action.', ['action' => ['Invalid']]);
        }
        if ($note !== null && ! is_string($note)) {
            HttpError::throw(422, 'A note must be text.', ['note' => ['Invalid']]);
        }
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;
        if ($note !== null && mb_strlen($note) > 1000) {
            HttpError::throw(422, 'Use at most 1000 characters.', ['note' => ['Too long']]);
        }
        if ($note === null && $act->needsNote()) {
            HttpError::throw(422, 'A note is required.', ['note' => ['Required']]);
        }

        return DB::transaction(function () use ($actor, $partner, $act, $note): ServicePartner {
            /** @var ServicePartner $p */
            $p = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            $before = ['verification' => $p->verification_status->value, 'accountStatus' => $p->account_status->value];
            $revoke = false;

            switch ($act) {
                case VerificationAction::ReviewStarted:
                    if (! in_array($p->verification_status, [VerificationStatus::Applied, VerificationStatus::InfoRequested], true)) {
                        HttpError::throw(409, 'Review can start only on new applications.');
                    }
                    $p->verification_status = VerificationStatus::UnderReview;
                    break;

                case VerificationAction::InfoRequested:
                    if ($p->verification_status === VerificationStatus::Verified) {
                        HttpError::throw(409, 'This partner is already verified.');
                    }
                    $p->verification_status = VerificationStatus::InfoRequested;
                    break;

                case VerificationAction::Approved:
                    if (! in_array($p->verification_status, [VerificationStatus::Applied, VerificationStatus::UnderReview, VerificationStatus::InfoRequested], true)) {
                        HttpError::throw(409, 'This application is not open for approval.');
                    }
                    $missing = self::missingDocuments($p);
                    if ($missing !== [] && $note === null) {
                        HttpError::throw(409, 'Missing required documents: '.implode(', ', $missing).'. Add a note to approve anyway.');
                    }
                    $p->verification_status = VerificationStatus::Verified;
                    $p->account_status = AccountStatus::Active;
                    PartnerDocument::query()
                        ->where('partner_id', $p->id)
                        ->where('status', DocumentStatus::Submitted->value)
                        ->update(['status' => DocumentStatus::Accepted->value, 'updated_at' => Carbon::now()]);
                    // Applicants become able to sign in. Model saves bump each user's version.
                    User::query()->where('partner_id', $p->id)->where('status', UserStatus::Invited->value)->get()
                        ->each(fn (User $u) => $u->forceFill(['status' => UserStatus::Active])->save());
                    break;

                case VerificationAction::Rejected:
                    $p->verification_status = VerificationStatus::Rejected;
                    $p->account_status = AccountStatus::Suspended;
                    $revoke = true;
                    break;

                case VerificationAction::Suspended:
                    if ($p->account_status === AccountStatus::Suspended) {
                        HttpError::throw(409, 'Already suspended.');
                    }
                    $p->account_status = AccountStatus::Suspended;
                    $revoke = true;
                    break;

                case VerificationAction::Reactivated:
                    if ($p->account_status !== AccountStatus::Suspended || $p->verification_status !== VerificationStatus::Verified) {
                        HttpError::throw(409, 'Only suspended, verified partners can be reactivated.');
                    }
                    $p->account_status = AccountStatus::Active;
                    break;

                case VerificationAction::Submitted:
                    break;
            }

            // A row-level change, or at least a new version for the history entry.
            $p->isDirty() ? $p->save() : $p->touch();

            if ($revoke) {
                /** @var list<string> $userIds */
                $userIds = User::query()->where('partner_id', $p->id)->pluck('id')->all();
                ConsoleSessions::revoke($userIds);
            }

            PartnerVerification::query()->create([
                'partner_id' => $p->id,
                'action' => $act,
                'note' => $note,
                'by_id' => $actor->id,
                'by_name' => PartnerActors::name($actor),
                'at' => Carbon::now(),
            ]);
            $historyCount = PartnerVerification::query()->where('partner_id', $p->id)->count();

            Audit::record(
                'partner.'.$act->value,
                $p,
                before: $before,
                after: ['verification' => $p->verification_status->value, 'accountStatus' => $p->account_status->value],
                reason: $note,
                entityLabel: $p->reference,
            );
            PartnerActivity::record($p, 'Verification: '.$act->label(), $note, $actor);
            PartnerNotifications::send(
                PartnerRecipients::partnerUsers($p, includeInvited: true),
                $act === VerificationAction::Approved ? 'Your CatApp partner account is approved' : 'Account update: '.$act->label(),
                $note ?? '',
                '/partner',
                'verification:'.$p->id.':'.$historyCount,
                $actor,
            );

            return $p->refresh();
        });
    }

    /**
     * Required document types (setting `partnerVerification.requiredDocuments`,
     * default gst, id_proof, bank) without a non-rejected document.
     *
     * @return list<string>
     */
    private static function missingDocuments(ServicePartner $partner): array
    {
        /** @var list<string> $required */
        $required = config('partners.verification.required_documents', ['gst', 'id_proof', 'bank']);
        /** @var list<string> $present */
        $present = PartnerDocument::query()
            ->where('partner_id', $partner->id)
            ->where('status', '!=', DocumentStatus::Rejected->value)
            ->distinct()
            ->pluck('type')
            ->map(fn ($t) => $t instanceof BackedEnum ? (string) $t->value : (string) $t)
            ->all();

        return array_values(array_diff($required, $present));
    }
}
