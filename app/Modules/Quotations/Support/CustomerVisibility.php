<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Domain\QuotationStatus;
use App\Modules\Quotations\Models\Quotation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether the customer sees a quotation in the app (M3b § A1). Visible when:
 *
 *   1. status `approved` and the approved version is the latest;
 *   2. an active pricing decision for that version, and no override pending;
 *   3. today (IST) ≤ the approved version's `validUntil`;
 *   4. the service is not cancelled and has no live acceptance (unreleased
 *      accepted line or booking that is not cancelled);
 *   5. staff have not hidden it;
 *   6. the event is not cancelled, completed or closed;
 *   plus (M3b addition, safer): it was never accepted directly by the
 *   customer and then released (its booking was cancelled) — such an offer
 *   does not come back on its own (`booking_cancelled`).
 *
 * `reasons()` evaluates many quotations in a fixed number of queries; the
 * first failing rule names the reason, else `visible`.
 */
final class CustomerVisibility
{
    public const VISIBLE = 'visible';

    public const NOT_APPROVED = 'not_approved';

    public const PRICING_PENDING = 'pricing_pending';

    public const EXPIRED = 'expired';

    public const SERVICE_BOOKED = 'service_booked';

    public const SERVICE_CANCELLED = 'service_cancelled';

    public const EVENT_CLOSED = 'event_closed';

    public const HIDDEN_BY_STAFF = 'hidden_by_staff';

    public const BOOKING_CANCELLED = 'booking_cancelled';

    public static function reason(Quotation $q, ?string $today = null): string
    {
        return self::reasons([$q], $today)[$q->id];
    }

    public static function isVisible(Quotation $q, ?string $today = null): bool
    {
        return self::reason($q, $today) === self::VISIBLE;
    }

    /**
     * @param  iterable<Quotation>  $quotations
     * @return array<string, string> quotation id => reason
     */
    public static function reasons(iterable $quotations, ?string $today = null): array
    {
        $list = [];
        foreach ($quotations as $q) {
            $list[$q->id] = $q;
        }
        if ($list === []) {
            return [];
        }
        $today ??= BusinessDate::today();
        $ids = array_keys($list);
        $eventIds = array_values(array_unique(array_map(fn (Quotation $q): string => $q->event_id, $list)));
        $srIds = array_values(array_unique(array_map(fn (Quotation $q): string => $q->service_request_id, $list)));

        $events = DB::table('events')->whereIn('id', $eventIds)->get(['id', 'cancelled_at', 'closed_at', 'status_internal'])->keyBy('id');
        $cancelledSrs = array_flip(DB::table('service_requests')->whereIn('id', $srIds)->whereNotNull('cancelled_at')->pluck('id')->map(fn ($v): string => (string) $v)->all());
        $booked = array_flip([
            ...DB::table('accepted_lines')->whereIn('service_request_id', $srIds)->whereNull('released_at')->pluck('service_request_id')->map(fn ($v): string => (string) $v)->all(),
            ...DB::table('bookings')->whereIn('service_request_id', $srIds)->where('status', '<>', BookingStatus::Cancelled->value)->pluck('service_request_id')->map(fn ($v): string => (string) $v)->all(),
        ]);
        $released = array_flip(DB::table('accepted_lines')->whereIn('quotation_id', $ids)->where('source', 'quotation')->whereNotNull('released_at')->pluck('quotation_id')->map(fn ($v): string => (string) $v)->all());

        $pricing = DB::table('pricing_decisions')->whereIn('quotation_id', $ids)
            ->whereIn('status', [PricingStatus::Active->value, PricingStatus::PendingApproval->value])
            ->get(['quotation_id', 'status', 'quotation_version']);
        $active = [];
        $pending = [];
        foreach ($pricing as $p) {
            if ($p->status === PricingStatus::Active->value) {
                $active[(string) $p->quotation_id] = (int) $p->quotation_version;
            } else {
                $pending[(string) $p->quotation_id] = true;
            }
        }

        $validUntil = self::validUntil(array_values($list));

        $out = [];
        foreach ($list as $id => $q) {
            $e = $events->get($q->event_id);
            $approved = $q->status === QuotationStatus::Approved && $q->approved_version !== null && $q->approved_version === $q->current_version;
            $valid = $validUntil[$id] ?? null;
            $out[$id] = match (true) {
                $e === null || $e->cancelled_at !== null || $e->closed_at !== null || $e->status_internal === EventStatus::Completed->value => self::EVENT_CLOSED,
                isset($cancelledSrs[$q->service_request_id]) => self::SERVICE_CANCELLED,
                isset($booked[$q->service_request_id]) => self::SERVICE_BOOKED,
                $q->status === QuotationStatus::Expired => self::EXPIRED,
                ! $approved => self::NOT_APPROVED,
                $valid === null || $valid < $today => self::EXPIRED,
                isset($pending[$id]) || ($active[$id] ?? null) !== $q->approved_version => self::PRICING_PENDING,
                isset($released[$id]) => self::BOOKING_CANCELLED,
                $q->customer_hidden_at !== null => self::HIDDEN_BY_STAFF,
                default => self::VISIBLE,
            };
        }

        return $out;
    }

    /**
     * The quotation's live direct acceptance, if any: `{lineId, at, bookingId, bookingReference}`.
     *
     * @return array{lineId: string, at: string|null, bookingId: string|null, bookingReference: string|null}|null
     */
    public static function acceptance(string $quotationId): ?array
    {
        $row = DB::table('accepted_lines as a')
            ->leftJoin('bookings as b', 'b.id', '=', 'a.booking_id')
            ->where('a.quotation_id', $quotationId)
            ->where('a.source', 'quotation')
            ->whereNull('a.released_at')
            ->first(['a.id', 'a.created_at', 'b.id as booking_id', 'b.reference']);
        if ($row === null) {
            return null;
        }

        return [
            'lineId' => (string) $row->id,
            'at' => $row->created_at !== null ? Carbon::parse((string) $row->created_at)->toIso8601ZuluString() : null,
            'bookingId' => $row->booking_id !== null ? (string) $row->booking_id : null,
            'bookingReference' => $row->reference !== null ? (string) $row->reference : null,
        ];
    }

    /**
     * Records the first time the quotation is customer-visible, notifies the
     * customer and emails the partner once ("Your quotation {ref} is now with the customer"). Call at
     * the end of every write that can make a quotation visible (approve,
     * override approved, shown again). Runs in the caller's transaction; a
     * derived column, so the quotation's version is not bumped.
     */
    public static function markShownIfVisible(Quotation $q): bool
    {
        if ($q->customer_first_shown_at !== null || ! self::isVisible($q)) {
            return false;
        }
        $now = Carbon::now();
        $updated = DB::table('quotations')->where('id', $q->id)->whereNull('customer_first_shown_at')->update(['customer_first_shown_at' => $now]);
        $q->setRawAttributes(array_merge($q->getAttributes(), ['customer_first_shown_at' => $now->format('Y-m-d H:i:s')]), true);
        if ($updated === 0) {
            return false;
        }
        QuotationNotifications::alertVisible($q);
        QuotationNotifications::notifyCustomer($q);

        return true;
    }

    /**
     * `validUntil` of each quotation's approved version (or latest, when none).
     *
     * @param  list<Quotation>  $quotations
     * @return array<string, string|null>
     */
    private static function validUntil(array $quotations): array
    {
        $pairs = array_values(array_filter(array_map(
            fn (Quotation $q): ?array => ($q->approved_version ?? $q->current_version) > 0 ? [$q->id, $q->approved_version ?? $q->current_version] : null,
            $quotations,
        )));
        if ($pairs === []) {
            return [];
        }
        $rows = DB::table('quotation_versions')
            ->where(function ($w) use ($pairs): void {
                foreach ($pairs as [$id, $version]) {
                    $w->orWhere(fn ($x) => $x->where('quotation_id', $id)->where('version', $version));
                }
            })
            ->get(['quotation_id', 'content']);
        $out = [];
        foreach ($rows as $r) {
            $content = is_string($r->content) ? json_decode($r->content, true) : null;
            $v = is_array($content) ? ($content['validUntil'] ?? null) : null;
            $out[(string) $r->quotation_id] = is_string($v) && $v !== '' ? $v : null;
        }

        return $out;
    }

    /**
     * Staff `customerVisibility` block (M3b § A4): `{visible, reason, hiddenAt,
     * hiddenByName, hiddenReason, firstShownAt}`.
     *
     * @return array{visible: bool, reason: string, hiddenAt: string|null, hiddenByName: string|null, hiddenReason: string|null, firstShownAt: string|null}
     */
    public static function block(Quotation $q): array
    {
        $reason = self::reason($q);
        $by = $q->customer_hidden_by_id !== null ? DB::table('users')->where('id', $q->customer_hidden_by_id)->value('name') : null;

        return [
            'visible' => $reason === self::VISIBLE,
            'reason' => $reason,
            'hiddenAt' => $q->customer_hidden_at?->toIso8601ZuluString(),
            'hiddenByName' => is_string($by) ? $by : null,
            'hiddenReason' => $q->customer_hidden_reason,
            'firstShownAt' => $q->customer_first_shown_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Staff `acceptedByCustomer` (M3b § A4): the live direct acceptance, or null.
     *
     * @return array{at: string|null, bookingId: string|null, bookingReference: string|null}|null
     */
    public static function acceptedByCustomer(Quotation $q): ?array
    {
        $a = self::acceptance($q->id);

        return $a === null ? null : ['at' => $a['at'], 'bookingId' => $a['bookingId'], 'bookingReference' => $a['bookingReference']];
    }
}
