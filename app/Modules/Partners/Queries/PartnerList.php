<?php

declare(strict_types=1);

namespace App\Modules\Partners\Queries;

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\Coverage;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Geo\GeoPoint;
use App\Shared\Http\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `GET /admin/partners` filters (mock `listPartners`, spec § 5.3):
 * `serviceCategoryId`, `city` (partner city or any service-area city,
 * case-insensitive), `verification` (one or a comma list), `accountStatus`,
 * `minRating` (1–5; unrated partners excluded), `search` (business name,
 * reference, contact name, city). Default sort `businessName asc`.
 *
 * With a `near` point (`nearLat` + `nearLng`) only partners whose service
 * areas cover it are listed (Coverage; `city`, if given, is the text
 * fallback for areas without coordinates), each with `distanceKm`, sorted by
 * distance, nulls last; the requested sort breaks ties.
 */
final class PartnerList
{
    /**
     * PartnerRow key => column. Figures without a column sort by name;
     * `activeBookings` sorts by the live count (see `page()`).
     */
    private const SORTS = [
        'businessName' => 'business_name',
        'reference' => 'reference',
        'contactName' => 'contact_name',
        'city' => 'city',
        'coverage' => 'city',
        'verification' => 'verification_status',
        'accountStatus' => 'account_status',
        'dailyCapacity' => 'daily_capacity',
        'rating' => 'rating_avg',
        'reviewCount' => 'rating_count',
        'logoColor' => 'logo_color',
        'activeBookings' => 'business_name',
        'responseRate' => 'business_name',
        'avgResponseHours' => 'business_name',
        'createdAt' => 'created_at',
    ];

    /** @return LengthAwarePaginator<int, mixed> items are `array{partner: ServicePartner, distanceKm: float|null}` */
    public static function page(ListQuery $q, ?GeoPoint $near = null): LengthAwarePaginator
    {
        $query = ServicePartner::query()->with('services');

        if (($service = $q->string('serviceCategoryId')) !== null) {
            $query->whereExists(fn ($s) => $s->selectRaw('1')->from('partner_services')
                ->whereColumn('partner_services.partner_id', 'service_partners.id')
                ->where('partner_services.service_category_id', $service));
        }

        $city = $q->string('city');
        if ($city !== null && $near === null) {
            self::whereCovers($query, mb_strtolower(trim($city)));
        }

        $verification = $q->list('verification');
        if ($verification !== []) {
            $valid = array_values(array_filter($verification, fn (string $v): bool => VerificationStatus::tryFrom($v) !== null));
            $query->whereIn('verification_status', $valid === [] ? [''] : $valid);
        }

        if (($account = $q->string('accountStatus')) !== null) {
            $query->where('account_status', AccountStatus::tryFrom($account)->value ?? '');
        }

        $minRating = $q->string('minRating');
        if ($minRating !== null) {
            if (! is_numeric($minRating) || (float) $minRating < 0 || (float) $minRating > 5) {
                throw ValidationException::withMessages(['minRating' => ['Use a rating from 1 to 5.']]);
            }
            if ((float) $minRating > 0) {
                $query->whereNotNull('rating_avg')->where('rating_avg', '>=', (float) $minRating);
            }
        }

        if ($q->search !== null) {
            $like = '%'.addcslashes(mb_strtolower($q->search), '%_\\').'%';
            $query->where(fn (Builder $w) => $w
                ->whereRaw('LOWER(business_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(reference) LIKE ?', [$like])
                ->orWhereRaw('LOWER(contact_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(city) LIKE ?', [$like]));
        }

        if ($q->sort === 'activeBookings') {
            // Bookings not cancelled or completed (PartnerStats `active`).
            $query->orderBy(
                DB::table('bookings')->selectRaw('count(*)')
                    ->whereColumn('bookings.partner_id', 'service_partners.id')
                    ->whereNotIn('bookings.status', ['cancelled', 'completed']),
                $q->dir,
            );
        } else {
            $q->applySort($query, self::SORTS, 'business_name', 'asc');
        }
        $query->orderBy('business_name')->orderBy('id');

        if ($near === null) {
            $page = $q->paginate($query);

            return new Paginator(
                array_map(fn (mixed $p): array => ['partner' => $p, 'distanceKm' => null], $page->items()),
                $page->total(),
                $page->perPage(),
                $page->currentPage(),
            );
        }

        $rows = [];
        foreach ($query->get() as $p) {
            $coverage = Coverage::of($p, $city ?? '', $near);
            if ($coverage['covers']) {
                $rows[] = ['partner' => $p, 'distanceKm' => $coverage['distanceKm']];
            }
        }
        $rows = Coverage::sortByDistance($rows);

        return new Paginator(
            array_slice($rows, ($q->page - 1) * $q->perPage, $q->perPage),
            count($rows),
            $q->perPage,
            $q->page,
        );
    }

    /**
     * Partner city or a service-area city equals `$city` (lower-cased, trimmed).
     *
     * @param  Builder<ServicePartner>  $query
     */
    public static function whereCovers(Builder $query, string $city): void
    {
        $query->where(function (Builder $w) use ($city): void {
            $w->whereRaw('LOWER(TRIM(city)) = ?', [$city]);
            if (DB::getDriverName() === 'pgsql') {
                $w->orWhereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(service_areas) AS area WHERE LOWER(TRIM(area->>'city')) = ?)", [$city]);
            } else {
                // Other drivers (local tooling only): a coarse match on the JSON text.
                $w->orWhereRaw('LOWER(service_areas) LIKE ?', ['%"city":"'.addcslashes($city, '%_\\').'"%']);
            }
        });
    }
}
