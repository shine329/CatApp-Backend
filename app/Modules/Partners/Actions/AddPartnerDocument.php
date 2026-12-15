<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\DocumentType;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Partners\Support\PartnerActors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Adds a verification document after registration (spec § 5.3 gap,
 * decision 10): `POST /admin/partners/{id}/documents` (staff) and
 * `POST /partner/documents` (the partner), body `{ type, label?, attachmentId }`.
 *
 * The attachment must have purpose `partner_document`, not be linked to any
 * other document, and — on the partner surface — have been uploaded by one
 * of the partner's users. The document starts `submitted`.
 */
final class AddPartnerDocument
{
    /** @param array<string, mixed> $input */
    public function __invoke(User $actor, ServicePartner $partner, array $input): ServicePartner
    {
        $errors = [];
        $type = is_string($input['type'] ?? null) ? DocumentType::tryFrom($input['type']) : null;
        if ($type === null) {
            $errors['type'] = ['Choose a document type'];
        }
        $label = $input['label'] ?? null;
        if ($label !== null && (! is_string($label) || mb_strlen(trim($label)) > 255)) {
            $errors['label'] = ['Use at most 255 characters'];
        }
        $attachmentId = $input['attachmentId'] ?? null;
        if (! is_string($attachmentId) || $attachmentId === '') {
            $errors['attachmentId'] = ['Upload the document first'];
        }
        if ($errors !== [] || ! is_string($attachmentId)) {
            HttpError::throw(422, 'Please correct the highlighted fields.', $errors);
        }

        $attachment = self::usableAttachment($actor, $partner, $attachmentId);
        $label = is_string($label) && trim($label) !== '' ? trim($label) : $attachment->original_name;

        try {
            return DB::transaction(function () use ($actor, $partner, $type, $label, $attachment): ServicePartner {
                /** @var ServicePartner $p */
                $p = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
                $document = PartnerDocument::query()->create([
                    'partner_id' => $p->id,
                    'type' => $type,
                    'label' => $label,
                    'attachment_id' => $attachment->id,
                    'status' => DocumentStatus::Submitted,
                ]);
                $p->touch();

                Audit::record('partner.document_added', $p, after: ['document' => $document->label, 'type' => $type->value], entityLabel: $p->reference);
                PartnerActivity::record($p, "Document added: {$document->label}", null, $actor);

                return $p->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            HttpError::throw(422, 'This file is already attached to a document.', ['attachmentId' => ['Already used']]);
        }
    }

    private static function usableAttachment(User $actor, ServicePartner $partner, string $id): Attachment
    {
        $attachment = strlen($id) === 26 ? Attachment::query()->find($id) : null;
        $ok = $attachment !== null
            && $attachment->purpose === 'partner_document'
            && ! PartnerDocument::query()->where('attachment_id', $attachment->id)->exists();

        if ($ok && PartnerActors::kind($actor) === 'partner') {
            // A partner may only attach files uploaded by one of its own users.
            $ok = $attachment->owner_type === (new User)->getMorphClass()
                && User::query()->whereKey($attachment->owner_id)->where('partner_id', $partner->id)->exists();
        }

        if (! $ok) {
            HttpError::throw(422, 'The document could not be found. Upload it again.', ['attachmentId' => ['Not found']]);
        }

        return $attachment;
    }
}
