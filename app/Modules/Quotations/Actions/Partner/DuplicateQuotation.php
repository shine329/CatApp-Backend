<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\Partner;

use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\PartnerScope;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/quotations/{id}/duplicate` (mock `partnerDuplicate`, spec
 * § 4.3): an alternative quotation for the same request, starting from the
 * source's draft (else its latest version), named "{packageName} —
 * alternative". No versions, pricing, review log or notes. Alternatives hang
 * off the group's root. A closed request → 409 (addition).
 */
final class DuplicateQuotation
{
    public const NOTHING = 'Nothing to duplicate.';

    public function __invoke(string $id, User $actor): Quotation
    {
        PartnerScope::partner($actor);

        return DB::transaction(function () use ($id, $actor): Quotation {
            $src = PartnerScope::quotation($id, $actor);
            $content = $src->draft ?? $src->latestVersion()?->content;
            if ($content === null) {
                throw Errors::conflict(self::NOTHING);
            }
            /** @var QuotationRequest $inv */
            $inv = QuotationRequest::query()->findOrFail($src->quotation_request_id);
            SaveDraft::assertRequestOpen($inv);

            $content['packageName'] = ((string) ($content['packageName'] ?? '')).' — alternative';

            $q = new Quotation;
            $q->forceFill([
                'reference' => ReferenceNumbers::next('QUO'),
                'event_id' => $src->event_id,
                'service_request_id' => $src->service_request_id,
                'quotation_request_id' => $src->quotation_request_id,
                'partner_id' => $src->partner_id,
                'service_category_id' => $src->service_category_id,
                'status' => QuotationStatus::Draft,
                'draft' => $content,
                'alternative_of' => $src->alternative_of ?? $src->id,
            ])->save();

            return $q->refresh();
        });
    }
}
