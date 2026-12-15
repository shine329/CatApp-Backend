<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Partners\Support\PartnerNotifications;
use App\Modules\Partners\Support\PartnerRecipients;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/partners/{id}/documents/{documentId}/review`
 * `{ status: accepted|rejected, note? }` (mock `reviewPartnerDocument`).
 */
final class ReviewPartnerDocument
{
    public function __invoke(User $actor, ServicePartner $partner, string $documentId, mixed $status, mixed $note): ServicePartner
    {
        $target = is_string($status) ? DocumentStatus::tryFrom($status) : null;
        if ($target === null || $target === DocumentStatus::Submitted) {
            HttpError::throw(422, 'Choose accept or reject.', ['status' => ['Invalid']]);
        }
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;
        if ($note !== null && mb_strlen($note) > 1000) {
            HttpError::throw(422, 'Use at most 1000 characters.', ['note' => ['Too long']]);
        }

        $document = PartnerDocument::query()->where('partner_id', $partner->id)->whereKey($documentId)->first();
        if ($document === null) {
            HttpError::throw(404, 'Document not found.');
        }
        if ($target === DocumentStatus::Rejected && $note === null) {
            HttpError::throw(422, 'Tell the partner why the document was rejected.', ['note' => ['Required']]);
        }

        return DB::transaction(function () use ($actor, $partner, $document, $target, $note): ServicePartner {
            /** @var ServicePartner $p */
            $p = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            $before = ['status' => $document->status->value, 'note' => $document->note];

            $document->status = $target;
            $document->note = $note; // accepting with a blank note clears it
            $document->save();
            $p->touch();

            $audit = Audit::record(
                $target === DocumentStatus::Accepted ? 'partner.document_accepted' : 'partner.document_rejected',
                $p,
                before: $before,
                after: ['document' => $document->label, 'status' => $target->value],
                reason: $note,
                entityLabel: $p->reference,
            );
            PartnerActivity::record($p, "{$p->business_name}: {$document->label} {$target->value}", $note, $actor);

            if ($target === DocumentStatus::Rejected) {
                PartnerNotifications::send(
                    PartnerRecipients::partnerUsers($p),
                    'Document rejected: '.$document->label,
                    $note,
                    '/partner/profile',
                    "doc-review:{$p->id}:{$document->id}:{$audit->id}",
                    $actor,
                );
            }

            return $p->refresh();
        });
    }
}
