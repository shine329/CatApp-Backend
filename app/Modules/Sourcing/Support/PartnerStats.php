<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Console `partnerStats` (M2 parts, spec § 4.2.1):
 *
 *   - `requests`: invitations not withdrawn by CatApp;
 *   - responded: those with `responded_at`, or quoted / declined;
 *   - `responseRate`: round(responded / requests · 100), null without requests;
 *   - `avgResponseHours`: mean of (responded_at − sent_at) in hours, 1 decimal;
 *   - `quotes`: quotations with at least one submitted version;
 *   - `rating`: the partner's M1 rating; `completed`: bookings arrive in M3 (0).
 *
 * Frozen signature (spec § 11.2); `forMany()` serves lists in two queries.
 */
final class PartnerStats
{
    /** @return array{requests: int, quotes: int, responseRate: int|null, avgResponseHours: float|null, rating: float|null, completed: int} */
    public static function for(string $partnerId): array
    {
        return self::forMany([$partnerId])[$partnerId];
    }

    /**
     * @param  list<string>  $partnerIds
     * @return array<string, array{requests: int, quotes: int, responseRate: int|null, avgResponseHours: float|null, rating: float|null, completed: int}>
     */
    public static function forMany(array $partnerIds): array
    {
        if ($partnerIds === []) {
            return [];
        }
        /** @var array<string, int> $requests */
        $requests = [];
        /** @var array<string, int> $responded */
        $responded = [];
        /** @var array<string, list<float>> $hours */
        $hours = [];

        $rows = DB::table('quotation_requests')
            ->whereIn('partner_id', $partnerIds)
            ->where('status', '!=', 'withdrawn_by_admin')
            ->get(['partner_id', 'status', 'sent_at', 'responded_at']);
        foreach ($rows as $r) {
            $pid = (string) $r->partner_id;
            $requests[$pid] = ($requests[$pid] ?? 0) + 1;
            if ($r->responded_at !== null || in_array($r->status, ['quoted', 'declined'], true)) {
                $responded[$pid] = ($responded[$pid] ?? 0) + 1;
            }
            if ($r->responded_at !== null) {
                $seconds = Carbon::parse((string) $r->responded_at)->getTimestamp() - Carbon::parse((string) $r->sent_at)->getTimestamp();
                $hours[$pid][] = $seconds / 3600;
            }
        }

        /** @var array<string, int> $quotes */
        $quotes = DB::table('quotations')
            ->whereIn('partner_id', $partnerIds)
            ->where('current_version', '>', 0)
            ->groupBy('partner_id')
            ->selectRaw('partner_id, count(*) as n')
            ->pluck('n', 'partner_id')
            ->map(fn ($n): int => (int) $n)
            ->all();

        $ratings = DB::table('service_partners')->whereIn('id', $partnerIds)->pluck('rating_avg', 'id');

        $out = [];
        foreach ($partnerIds as $pid) {
            $rating = $ratings->get($pid);
            $n = $requests[$pid] ?? 0;
            $h = $hours[$pid] ?? [];
            $out[$pid] = [
                'requests' => $n,
                'quotes' => $quotes[$pid] ?? 0,
                'responseRate' => $n > 0 ? (int) round(($responded[$pid] ?? 0) / $n * 100) : null,
                'avgResponseHours' => $h !== [] ? round(array_sum($h) / count($h), 1) : null,
                'rating' => $rating !== null ? (float) $rating : null,
                'completed' => 0,
            ];
        }

        return $out;
    }
}
