<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/events/{id}/attachments` (mock `addEventAttachment`): the body
 * is a console `Attachment`; only `id` is read and it must exist (422).
 * Linking twice is a no-op. Activity entity `document` "Document added:
 * {name}", internal when the file's visibility is `internal`. Partner
 * registration files cannot be linked.
 */
final class AddEventAttachment
{
    public const NOT_FOUND = 'One of the attachments could not be found.';

    public function __construct(private readonly EventVisibility $visibility) {}

    public function __invoke(string $id, mixed $attachmentId, User $actor): void
    {
        $attachment = is_string($attachmentId) && $attachmentId !== '' && strlen($attachmentId) <= 26
            ? Attachment::query()->find($attachmentId)
            : null;
        if ($attachment === null || $attachment->purpose === 'partner_registration') {
            throw Errors::invalid(['id' => [self::NOT_FOUND]], self::NOT_FOUND);
        }

        DB::transaction(function () use ($id, $attachment, $actor): void {
            $event = $this->visibility->findOrFail($id, $actor, lock: true);
            if (EventAttachments::isLinked($event->id, $attachment->id)) {
                return;
            }
            if (EventAttachments::count($event->id) >= 100) {
                throw Errors::invalid(['id' => ['This event already has 100 files.']]);
            }

            EventAttachments::link($event->id, $attachment->id, 'staff', $actor->id);
            $event->touch();
            EventActivity::record(
                $event->id,
                'document',
                $attachment->id,
                "Document added: {$attachment->original_name}",
                null,
                ActivityActor::staff($actor),
                internal: $attachment->visibility === 'internal',
            );
        });
    }
}
