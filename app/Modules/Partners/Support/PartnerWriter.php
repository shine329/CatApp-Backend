<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Partners\Domain\CommissionModel;
use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\ServicePartner;

/**
 * Writes normalised `PartnerInput` values to a partner and its child tables,
 * and reports what changed (for audit and activity). Call inside the Action's
 * transaction; the partner row must already exist.
 */
final class PartnerWriter
{
    /** API key => service_partners column, for the scalar fields. */
    private const COLUMNS = [
        'businessName' => 'business_name',
        'contactName' => 'contact_name',
        'phone' => 'phone',
        'email' => 'email',
        'city' => 'city',
        'address' => 'address',
        'serviceAreas' => 'service_areas',
        'description' => 'description',
        'yearsOfExperience' => 'years_of_experience',
        'dailyCapacity' => 'daily_capacity',
        'relationshipManagerId' => 'relationship_manager_id',
        'logoColor' => 'logo_color',
    ];

    /**
     * Applies the values; returns `[before, after]` keyed by API name for the
     * keys whose value actually changed. Bumps `version` once when anything did
     * (unless $bumpVersion is false: child rows of a partner being created).
     *
     * @param  array<string, mixed>  $values  from PartnerInput::validate
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function apply(ServicePartner $partner, array $values, bool $bumpVersion = true): array
    {
        $before = [];
        $after = [];

        foreach (self::COLUMNS as $key => $column) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $old = $partner->getAttribute($column);
            $new = $values[$key];
            if ($key === 'serviceAreas' && is_array($old)) {
                $old = PartnerInput::canonicalAreas($old);
            }
            if ($old !== $new) {
                $before[$key] = $old;
                $after[$key] = $new;
                $partner->setAttribute($column, $new);
            }
        }

        if (array_key_exists('location', $values)) {
            // false = clear; else { lat, lng, placeId|null }.
            $loc = is_array($values['location']) ? $values['location'] : null;
            $old = $partner->locationApi();
            $new = $loc === null ? null : array_filter(['lat' => $loc['lat'], 'lng' => $loc['lng'], 'placeId' => $loc['placeId']], fn ($v) => $v !== null);
            if ($old !== $new) {
                $before['location'] = $old;
                $after['location'] = $new;
                $partner->location_lat = $loc['lat'] ?? null;
                $partner->location_lng = $loc['lng'] ?? null;
                $partner->location_place_id = $loc['placeId'] ?? null;
            }
        }

        if (array_key_exists('services', $values) && is_array($values['services'])) {
            /** @var list<array{serviceCategoryId: string, startingPrice: int|null, description: string|null}> $services */
            $services = $values['services'];
            $old = self::servicesSnapshot($partner);
            if ($old !== $services) {
                self::syncServices($partner, $services);
                $before['services'] = $old;
                $after['services'] = $services;
            }
        }

        if (array_key_exists('packages', $values) && is_array($values['packages'])) {
            /** @var list<array{id: string|null, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}> $packages */
            $packages = $values['packages'];
            $old = self::packagesSnapshot($partner);
            $new = self::syncPackages($partner, $packages, $old);
            if ($new !== $old) {
                $before['packages'] = $old;
                $after['packages'] = $new;
            }
        }

        if (array_key_exists('commission', $values) && is_array($values['commission'])) {
            $current = $partner->currentCommission();
            $old = $current?->toApi();
            /** @var array{model: CommissionModel, rateBp: int|null, fixedFee: int|null, notes: string|null, effectiveFrom: string} $c */
            $c = $values['commission'];
            $new = array_filter([
                'model' => $c['model']->value,
                'rate' => $c['rateBp'],
                'fixedFee' => $c['fixedFee'],
                'notes' => $c['notes'],
                'effectiveFrom' => $c['effectiveFrom'],
            ], fn ($v) => $v !== null);
            if ($old !== $new) {
                CommissionAgreement::query()->create([
                    'partner_id' => $partner->id,
                    'model' => $c['model'],
                    'rate_bp' => $c['rateBp'],
                    'fixed_fee' => $c['fixedFee'],
                    'notes' => $c['notes'],
                    'effective_from' => $c['effectiveFrom'],
                ]);
                $before['commission'] = $old;
                $after['commission'] = $new;
            }
        }

        if ($after !== [] && $bumpVersion) {
            if ($partner->isDirty()) {
                $partner->save();
            } else {
                // Child rows changed only: still a new version of the aggregate.
                $partner->touch();
            }
        }

        return [$before, $after];
    }

    /** @return list<array{serviceCategoryId: string, startingPrice: int|null, description: string|null}> */
    private static function servicesSnapshot(ServicePartner $partner): array
    {
        return array_values($partner->services()->get()->map(fn (PartnerService $s): array => [
            'serviceCategoryId' => $s->service_category_id,
            'startingPrice' => $s->starting_price,
            'description' => $s->description,
        ])->all());
    }

    /** @param list<array{serviceCategoryId: string, startingPrice: int|null, description: string|null}> $services */
    private static function syncServices(ServicePartner $partner, array $services): void
    {
        PartnerService::query()->where('partner_id', $partner->id)->delete();
        foreach ($services as $i => $s) {
            PartnerService::query()->insert([
                'partner_id' => $partner->id,
                'service_category_id' => $s['serviceCategoryId'],
                'starting_price' => $s['startingPrice'],
                'description' => $s['description'],
                'sort_order' => $i,
            ]);
        }
    }

    /** @return list<array{id: string, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}> */
    private static function packagesSnapshot(ServicePartner $partner): array
    {
        return array_values($partner->packages()->get()->map(fn (PartnerPackage $p): array => [
            'id' => $p->id,
            'serviceCategoryId' => $p->service_category_id,
            'name' => $p->name,
            'description' => $p->description,
            'startingPrice' => $p->starting_price,
        ])->all());
    }

    /**
     * Replaces the package list. A package that sends the id of one of this
     * partner's packages keeps that id; anything else gets a new one.
     *
     * @param  list<array{id: string|null, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}>  $packages
     * @param  list<array{id: string, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}>  $old
     * @return list<array{id: string, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}>
     */
    private static function syncPackages(ServicePartner $partner, array $packages, array $old): array
    {
        // Same content (ids aside, or matching ids): nothing to write.
        $strip = fn (array $rows): array => array_map(fn (array $r): array => array_diff_key($r, ['id' => true]), $rows);
        $idsOk = array_filter(array_column($packages, 'id'), fn ($id) => $id !== null) === []
            || array_column($packages, 'id') === array_column($old, 'id');
        if ($idsOk && $strip($packages) === $strip($old)) {
            return $old;
        }

        $existingIds = array_column($old, 'id');
        $kept = [];
        $result = [];

        foreach ($packages as $i => $p) {
            $id = $p['id'] !== null && in_array($p['id'], $existingIds, true) && ! in_array($p['id'], $kept, true) ? $p['id'] : null;
            $attributes = [
                'service_category_id' => $p['serviceCategoryId'],
                'name' => $p['name'],
                'description' => $p['description'],
                'starting_price' => $p['startingPrice'],
                'sort_order' => $i,
            ];
            if ($id !== null) {
                PartnerPackage::query()->whereKey($id)->update($attributes);
                $kept[] = $id;
            } else {
                $id = PartnerPackage::query()->create(['partner_id' => $partner->id, ...$attributes])->id;
                $kept[] = $id;
            }
            $result[] = [
                'id' => $id,
                'serviceCategoryId' => $p['serviceCategoryId'],
                'name' => $p['name'],
                'description' => $p['description'],
                'startingPrice' => $p['startingPrice'],
            ];
        }

        PartnerPackage::query()->where('partner_id', $partner->id)->whereNotIn('id', $kept === [] ? [''] : $kept)->delete();

        return $result;
    }
}
