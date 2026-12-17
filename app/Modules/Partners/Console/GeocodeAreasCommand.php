<?php

declare(strict_types=1);

namespace App\Modules\Partners\Console;

use App\Modules\Audit\Audit;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerInput;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fills coordinates for service areas and partner base locations that lack
 * them, using the Google Geocoding API (region=in):
 *   php artisan catapp:geocode-areas            dry run: shows what it would set
 *   php artisan catapp:geocode-areas --apply    writes it
 * Needs GOOGLE_MAPS_SERVER_KEY. The key is never printed or logged.
 */
final class GeocodeAreasCommand extends Command
{
    private const ENDPOINT = 'https://maps.googleapis.com/maps/api/geocode/json';

    protected $signature = 'catapp:geocode-areas {--apply : write the coordinates (default: dry run)}';

    protected $description = 'Fill missing coordinates of partner service areas and base locations (Google Geocoding)';

    /** @var array<string, array{lat: float, lng: float, placeId: string}|string> address => hit, or the reason it failed */
    private array $cache = [];

    public function handle(): int
    {
        $key = config('services.google_maps.server_key');
        if (! is_string($key) || trim($key) === '') {
            $this->warn('GOOGLE_MAPS_SERVER_KEY is not set, so nothing was geocoded.');
            $this->line('Create a server key in Google Cloud (APIs & Services → Credentials) with the Geocoding API enabled,');
            $this->line('restrict it to the Geocoding API, then set GOOGLE_MAPS_SERVER_KEY in .env (or the Railway variables) and run this again.');

            return self::SUCCESS;
        }
        $key = trim($key);
        $apply = (bool) $this->option('apply');

        $found = [];
        $unresolved = [];
        $changedPartners = 0;

        foreach (ServicePartner::query()->orderBy('business_name')->orderBy('id')->cursor() as $partner) {
            $areas = PartnerInput::canonicalAreas($partner->service_areas);
            $areasChanged = false;
            foreach ($areas as $i => $area) {
                if (isset($area['lat'], $area['lng'])) {
                    continue;
                }
                $hit = $this->geocode($area['city'], $key);
                if (is_string($hit)) {
                    $unresolved[] = [$partner->business_name, "service area {$area['city']}", $hit];

                    continue;
                }
                $areas[$i] = [...$area, 'placeId' => $area['placeId'] ?? $hit['placeId'], 'lat' => $hit['lat'], 'lng' => $hit['lng']];
                $areasChanged = true;
                $found[] = [$partner->business_name, "service area {$area['city']}", sprintf('%.5f, %.5f', $hit['lat'], $hit['lng'])];
            }

            $location = null;
            if ($partner->location_lat === null || $partner->location_lng === null) {
                $address = trim($partner->address) !== '' ? trim($partner->address).', '.$partner->city : $partner->city;
                $hit = $this->geocode($address, $key);
                if (is_string($hit)) {
                    $unresolved[] = [$partner->business_name, 'base location', $hit];
                } else {
                    $location = $hit;
                    $found[] = [$partner->business_name, 'base location', sprintf('%.5f, %.5f', $hit['lat'], $hit['lng'])];
                }
            }

            if ($apply && ($areasChanged || $location !== null)) {
                DB::transaction(function () use ($partner, $areas, $areasChanged, $location): void {
                    $before = ['serviceAreas' => PartnerInput::canonicalAreas($partner->service_areas), 'location' => $partner->locationApi()];
                    if ($areasChanged) {
                        $partner->service_areas = $areas;
                    }
                    if ($location !== null) {
                        $partner->location_lat = $location['lat'];
                        $partner->location_lng = $location['lng'];
                        $partner->location_place_id = $location['placeId'];
                    }
                    $partner->save();
                    Audit::record('partner.geocoded', $partner, before: $before, after: ['serviceAreas' => $areas, 'location' => $partner->locationApi()], entityLabel: $partner->reference);
                });
                $changedPartners++;
            }
        }

        if ($found !== []) {
            $this->table(['Partner', 'What', 'Lat, lng'], $found);
        }
        if ($unresolved !== []) {
            $this->warn('Could not resolve:');
            $this->table(['Partner', 'What', 'Why'], $unresolved);
        }
        if ($found === [] && $unresolved === []) {
            $this->info('Every service area and base location already has coordinates.');
        } elseif ($apply) {
            $this->info("Updated {$changedPartners} partner(s).");
        } else {
            $this->info('Dry run: nothing was written. Run with --apply to save these coordinates.');
        }

        return self::SUCCESS;
    }

    /** @return array{lat: float, lng: float, placeId: string}|string the hit, or why it failed */
    private function geocode(string $address, string $key): array|string
    {
        $address = trim($address);
        if ($address === '') {
            return 'no address or city';
        }
        $cacheKey = mb_strtolower($address);
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        try {
            $response = Http::timeout(10)->acceptJson()->get(self::ENDPOINT, ['address' => $address, 'region' => 'in', 'key' => $key]);
        } catch (Throwable) {
            // Exception messages can carry the request URL, and so the key: print none of it.
            return $this->cache[$cacheKey] = 'the Geocoding API could not be reached';
        }

        $status = $response->json('status');
        $lat = $response->json('results.0.geometry.location.lat');
        $lng = $response->json('results.0.geometry.location.lng');
        $placeId = $response->json('results.0.place_id');
        if (! $response->successful() || $status !== 'OK' || ! is_numeric($lat) || ! is_numeric($lng) || ! is_string($placeId)) {
            $why = is_string($status) && $status !== '' ? $status : 'HTTP '.$response->status();

            return $this->cache[$cacheKey] = "Geocoding API: {$why}";
        }

        return $this->cache[$cacheKey] = ['lat' => (float) $lat, 'lng' => (float) $lng, 'placeId' => $placeId];
    }
}
