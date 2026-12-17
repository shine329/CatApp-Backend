<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Support\ProposalAccess;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /admin/proposals/{id}/internal-notes` (mock `saveInternalNotes`):
 * editable in any status, never shown to the customer.
 */
final class SaveInternalNotes
{
    public const MAX = 10000;

    public function __construct(private readonly ProposalAccess $access) {}

    public function __invoke(string $id, mixed $notes, User $actor): void
    {
        $text = trim(is_string($notes) ? $notes : '');
        DB::transaction(function () use ($id, $text, $actor): void {
            [$p] = $this->access->findOrFail($id, $actor, lock: true);
            if (mb_strlen($text) > self::MAX) {
                throw Errors::make(422, 'Internal notes are limited to 10,000 characters.', ['notes' => ['Too long']]);
            }
            if ($text === $p->internal_notes) {
                return;
            }
            $before = $p->internal_notes;
            $p->internal_notes = $text;
            $p->save();

            Audit::record('proposal.internal_notes_changed', $p, before: ['internalNotes' => $before], after: ['internalNotes' => $text], entityLabel: $p->reference);
        });
    }
}
