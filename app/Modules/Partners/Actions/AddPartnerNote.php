<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Customers\Models\InternalNote;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/partners/{id}/notes` `{ text }` (mock `addPartnerNote`): a
 * staff-only internal note plus the internal activity "Internal note added".
 * Not an edit of the partner record, so its version is unchanged.
 */
final class AddPartnerNote
{
    public const MAX_LENGTH = 5000;

    public function __invoke(User $actor, ServicePartner $partner, mixed $text): void
    {
        $text = is_string($text) ? trim($text) : '';
        if ($text === '') {
            HttpError::throw(422, 'Note cannot be empty.', ['text' => ['Required']]);
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            HttpError::throw(422, 'Use at most '.self::MAX_LENGTH.' characters.', ['text' => ['Too long']]);
        }

        DB::transaction(function () use ($actor, $partner, $text): void {
            $note = new InternalNote;
            $note->subject_type = $partner->getMorphClass();
            $note->subject_id = $partner->id;
            $note->text = $text;
            $note->author_id = $actor->id;
            $note->author_name = $actor->name;
            $note->created_at = Carbon::now();
            $note->save();

            PartnerActivity::record($partner, 'Internal note added', $text, $actor);
        });
    }
}
