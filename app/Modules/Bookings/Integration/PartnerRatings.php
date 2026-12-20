<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Integration;

use Illuminate\Support\Facades\DB;

/**
 * Partner rating (spec § 2.4; console `partnerStats.rating`): mean of the
 * partner's verified reviews, rounded half-up to 1 decimal, and their count.
 * A partner without reviews keeps the rating imported or entered on the
 * partner record (`service_partners.rating_avg` / `rating_count`), so
 * onboarding figures still show until the first review arrives.
 *
 * Whoever writes or replaces a review calls `refresh()` so the stored
 * columns (partner lists sort and filter on them) follow the reviews.
 */
final class PartnerRatings
{
    /** @return array{rating: float|null, reviewCount: int} */
    public static function for(string $partnerId): array
    {
        return self::forMany([$partnerId])[$partnerId];
    }

    /**
     * @param  list<string>  $partnerIds
     * @return array<string, array{rating: float|null, reviewCount: int}>
     */
    public static function forMany(array $partnerIds): array
    {
        if ($partnerIds === []) {
            return [];
        }
        $reviews = DB::table('reviews')
            ->whereIn('partner_id', $partnerIds)
            ->where('verified', true)
            ->groupBy('partner_id')
            ->selectRaw('partner_id, count(*) as n, sum(rating) as total')
            ->get()
            ->keyBy('partner_id');
        $stored = DB::table('service_partners')->whereIn('id', $partnerIds)->get(['id', 'rating_avg', 'rating_count'])->keyBy('id');

        $out = [];
        foreach ($partnerIds as $pid) {
            $r = $reviews->get($pid);
            if ($r !== null && (int) $r->n > 0) {
                $out[$pid] = ['rating' => self::mean((int) $r->total, (int) $r->n), 'reviewCount' => (int) $r->n];

                continue;
            }
            $s = $stored->get($pid);
            $out[$pid] = [
                'rating' => $s !== null && $s->rating_avg !== null ? (float) $s->rating_avg : null,
                'reviewCount' => $s !== null ? (int) $s->rating_count : 0,
            ];
        }

        return $out;
    }

    /** Stores the review-based rating on the partner (`rating_avg`, `rating_count`); no-op without reviews. */
    public static function refresh(string $partnerId): void
    {
        $row = DB::table('reviews')->where('partner_id', $partnerId)->where('verified', true)
            ->selectRaw('count(*) as n, coalesce(sum(rating), 0) as total')->first();
        $n = $row !== null ? (int) $row->n : 0;
        if ($n === 0) {
            return;
        }
        DB::table('service_partners')->where('id', $partnerId)->update([
            'rating_avg' => number_format(self::mean((int) $row->total, $n), 1, '.', ''),
            'rating_count' => $n,
        ]);
    }

    /** Mean of integer ratings, half-up to one decimal (integer maths, no float drift). */
    private static function mean(int $total, int $count): float
    {
        // round(total / count, 1) half-up = floor((20·total + count) / (2·count)) / 10
        return intdiv(20 * $total + $count, 2 * $count) / 10;
    }
}
