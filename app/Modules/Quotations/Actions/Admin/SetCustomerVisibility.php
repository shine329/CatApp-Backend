<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Modules\Quotations\Support\QuotationActivity;
use App\Modules\Quotations\Support\StaffQuotations;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/quotations/{id}/customer-visibility` `{visible, reason?}`
 * (M3b § A1; quotations.review or quotations.approve).
 * `If-Unmodified-Since-Version` required (428 / 409).
 *
 *   - `visible` not a boolean → 422;
 *   - hiding needs a reason → 422 "Say why the customer should not see this
 *     quotation."; a quotation the customer has already accepted cannot be
 *     hidden → 409;
 *   - hiding: hidden at/by/reason, audit `quotation.customer_hidden`,
 *     internal activity; nobody is notified;
 *   - showing again: clears them, audit `quotation.customer_shown`, internal
 *     activity; if it now becomes visible for the first time, the partner is
 *     emailed (once ever, `customer_first_shown_at`);
 *   - already in the requested state → no change (no version bump).
 */
final class SetCustomerVisibility
{
    public const REASON_REQUIRED = 'Say why the customer should not see this quotation.';

    public const VISIBLE_REQUIRED = 'Choose whether the customer can see this quotation.';

    public const ACCEPTED = 'The customer has already accepted this quotation.';

    public function __construct(private readonly StaffQuotations $quotations) {}

    public function __invoke(Request $request, string $id, User $actor): Quotation
    {
        $visible = $request->json('visible');
        if (! is_bool($visible)) {
            throw Errors::invalid(['visible' => [self::VISIBLE_REQUIRED]], self::VISIBLE_REQUIRED);
        }
        $raw = $request->input('reason');
        if ($raw !== null && ! is_string($raw)) {
            throw Errors::invalid(['reason' => ['Send text.']]);
        }
        $reason = trim((string) $raw);
        if (mb_strlen($reason) > 1000) {
            throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
        }
        if (! $visible && $reason === '') {
            throw Errors::invalid(['reason' => [self::REASON_REQUIRED]], self::REASON_REQUIRED);
        }

        return DB::transaction(function () use ($request, $id, $actor, $visible, $reason): Quotation {
            $q = $this->quotations->find($id, $actor, lock: true);
            VersionCheck::assert($request, $q, required: true);
            $hidden = $q->customer_hidden_at !== null;

            if (! $visible && ! $hidden) {
                if (CustomerVisibility::acceptance($q->id) !== null) {
                    throw Errors::conflict(self::ACCEPTED);
                }
                $q->customer_hidden_at = Carbon::now();
                $q->customer_hidden_by_id = $actor->id;
                $q->customer_hidden_reason = $reason;
                $q->save();
                Audit::record('quotation.customer_hidden', $q, after: ['hidden' => true], reason: $reason, actor: $actor, entityLabel: $q->reference);
                QuotationActivity::staff($q->event_id, 'quotation', $q->id, "{$q->reference} hidden from the customer", $reason, $actor);
            } elseif ($visible && $hidden) {
                $before = ['hidden' => true, 'reason' => $q->customer_hidden_reason];
                $q->customer_hidden_at = null;
                $q->customer_hidden_by_id = null;
                $q->customer_hidden_reason = null;
                $q->save();
                Audit::record('quotation.customer_shown', $q, before: $before, after: ['hidden' => false], reason: $reason !== '' ? $reason : null, actor: $actor, entityLabel: $q->reference);
                QuotationActivity::staff($q->event_id, 'quotation', $q->id, "{$q->reference} shown to the customer again", $reason !== '' ? $reason : null, $actor);
                CustomerVisibility::markShownIfVisible($q);
            }

            return $q;
        });
    }
}
