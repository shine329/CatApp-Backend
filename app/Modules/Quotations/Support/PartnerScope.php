<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Sourcing\Models\QuotationRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Partner scoping (spec § 5): a partner user sees only its own partner's
 * requests and quotations; anything else is 404 (never 403), so other
 * partners cannot probe for existence.
 */
final class PartnerScope
{
    public const REQUEST_NOT_FOUND = 'Request not found.';

    public static function partner(User $user): ServicePartner
    {
        $partner = $user->partner_id !== null ? ServicePartner::query()->find($user->partner_id) : null;
        if ($partner === null) {
            throw new HttpException(403, 'Partner workspace only.');
        }

        return $partner;
    }

    public static function invitation(string $id, User $user, bool $lock = false): QuotationRequest
    {
        $query = QuotationRequest::query()->whereKey($id)->where('partner_id', $user->partner_id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $inv = $user->partner_id !== null ? $query->first() : null;
        if ($inv === null) {
            throw new HttpException(404, self::REQUEST_NOT_FOUND);
        }

        return $inv;
    }

    public static function quotation(string $id, User $user, bool $lock = false): Quotation
    {
        $query = Quotation::query()->whereKey($id)->where('partner_id', $user->partner_id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $q = $user->partner_id !== null ? $query->first() : null;
        if ($q === null) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }

        return $q;
    }

    /**
     * `PartnerQuotationView` = `{quotation, request}`.
     *
     * @return array{quotation: array<string, mixed>, request: array<string, mixed>}
     */
    public static function view(Quotation $q): array
    {
        $inv = QuotationRequest::query()->findOrFail($q->quotation_request_id);

        return [
            'quotation' => QuotationPresenter::partner($q, full: true),
            'request' => PartnerRequestViews::one($inv),
        ];
    }
}
