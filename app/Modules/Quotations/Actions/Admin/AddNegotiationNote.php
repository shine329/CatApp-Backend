<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Support\ReviewLog;
use App\Modules\Quotations\Support\StaffQuotations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/negotiation-notes` `{note}` (mock
 * `addNegotiationNote`, spec § 4.4): blank → no-op; appends
 * "[yyyy-MM-dd HH:mm UTC · name] note" on a new line (internal only);
 * review log `negotiation_note`; audit `quotation.negotiation_note_added`.
 */
final class AddNegotiationNote
{
    public function __construct(private readonly StaffQuotations $quotations) {}

    public function __invoke(string $id, mixed $note, User $actor): void
    {
        DB::transaction(function () use ($id, $note, $actor): void {
            $q = $this->quotations->find($id, $actor, lock: true);
            $note = is_string($note) ? trim($note) : '';
            if ($note === '') {
                return;
            }
            $stamp = '['.Carbon::now('UTC')->format('Y-m-d H:i').' · '.$actor->name.'] ';
            $q->negotiation_notes = $q->negotiation_notes !== '' ? "{$q->negotiation_notes}\n{$stamp}{$note}" : "{$stamp}{$note}";
            $q->save();

            ReviewLog::add($q, 'negotiation_note', $actor, $note);
            Audit::record('quotation.negotiation_note_added', $q, reason: $note, actor: $actor, entityLabel: $q->reference);
        });
    }
}
