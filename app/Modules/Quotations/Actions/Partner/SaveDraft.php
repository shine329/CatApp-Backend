<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Quotations\Support\QuotationContentInput;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Partner quotation drafts (mock `partnerSaveDraft`, spec § 4.3).
 *
 * `create()` — `POST /partner/requests/{id}/quotations`: when the invitation
 * already has a main quotation this is a save on it (`created = false`);
 * else a new `draft` quotation with a `QUO-` reference, and a `sent|viewed`
 * invitation becomes `accepted`.
 * `save()` — `PUT /partner/quotations/{id}/draft`: optional version header
 * (decision 2); closed quotations → 409.
 *
 * Closed requests (`declined`, `withdrawn_by_admin`, `expired`) → 409. Shape
 * validation only (422). No audit or activity (mock).
 */
final class SaveDraft
{
    public const REQUEST_CLOSED = 'This request is closed.';

    /** Invitation statuses that end the partner's work on a request. */
    public const CLOSED_REQUEST = ['declined', 'withdrawn_by_admin', 'expired'];

    /** @return array{quotation: Quotation, created: bool} */
    public function create(string $invitationId, mixed $body, User $actor): array
    {
        PartnerScope::partner($actor);
        $content = QuotationContentInput::normalize($body);

        return DB::transaction(function () use ($invitationId, $content, $actor): array {
            $inv = PartnerScope::invitation($invitationId, $actor, lock: true);
            self::assertRequestOpen($inv);

            $existing = Quotation::query()
                ->where('quotation_request_id', $inv->id)
                ->whereNull('alternative_of')
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                return ['quotation' => $this->store($existing, $content), 'created' => false];
            }

            /** @var ServiceRequest $sr */
            $sr = ServiceRequest::query()->findOrFail($inv->service_request_id);
            $q = new Quotation;
            $q->forceFill([
                'reference' => ReferenceNumbers::next('QUO'),
                'event_id' => $inv->event_id,
                'service_request_id' => $inv->service_request_id,
                'quotation_request_id' => $inv->id,
                'partner_id' => $inv->partner_id,
                'service_category_id' => $sr->service_category_id,
                'status' => QuotationStatus::Draft,
                'draft' => $content,
            ])->save();

            if ($inv->status === InvitationStatus::Sent || $inv->status === InvitationStatus::Viewed) {
                $inv->status = InvitationStatus::Accepted;
                $inv->responded_at ??= Carbon::now();
                $inv->save();
            }

            return ['quotation' => $q->refresh(), 'created' => true];
        });
    }

    public function save(string $quotationId, mixed $body, Request $request, User $actor): Quotation
    {
        PartnerScope::partner($actor);
        $content = QuotationContentInput::normalize($body);

        return DB::transaction(function () use ($quotationId, $content, $request, $actor): Quotation {
            $q = PartnerScope::quotation($quotationId, $actor, lock: true);
            /** @var QuotationRequest $inv */
            $inv = QuotationRequest::query()->findOrFail($q->quotation_request_id);
            self::assertRequestOpen($inv);
            VersionCheck::assert($request, $q);

            return $this->store($q, $content);
        });
    }

    public static function assertRequestOpen(QuotationRequest $inv): void
    {
        if (in_array($inv->status->value, self::CLOSED_REQUEST, true)) {
            throw Errors::conflict(self::REQUEST_CLOSED);
        }
    }

    /** @param array<string, mixed> $content */
    private function store(Quotation $q, array $content): Quotation
    {
        if (in_array($q->status, [QuotationStatus::Rejected, QuotationStatus::Withdrawn, QuotationStatus::Superseded, QuotationStatus::Expired], true)) {
            throw Errors::conflict("This quotation is {$q->status->value} and can no longer be edited.");
        }
        $q->draft = $content;
        $q->save();

        return $q;
    }
}
