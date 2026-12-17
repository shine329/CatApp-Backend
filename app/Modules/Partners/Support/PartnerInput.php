<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\CommissionModel;
use App\Shared\Geo\GeoPoint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Validates and normalises partner profile fields (spec § 5.3 create/update,
 * § 5.4 registration, § 5.5 own profile). Field keys are the API's camelCase
 * names; every message lands under its field and the request fails with
 * `422 "Please correct the highlighted fields."`.
 *
 * Only keys present in the input are validated and returned, so the same
 * rules serve create (all required keys present) and partial updates.
 */
final class PartnerInput
{
    public const INVALID = 'Please correct the highlighted fields.';

    public const CAPACITY_MESSAGE = 'Daily capacity must be 1–50.';

    /** Keys staff may set on create and update (spec § 5.3). */
    public const STAFF_KEYS = [
        'businessName', 'contactName', 'phone', 'email', 'city', 'address', 'services', 'serviceAreas',
        'description', 'yearsOfExperience', 'dailyCapacity', 'packages', 'relationshipManagerId', 'logoColor', 'commission', 'location',
    ];

    /** Keys a partner may change on their own profile (spec § 5.5). */
    public const OWN_PROFILE_KEYS = [
        'description', 'contactName', 'phone', 'email', 'address', 'serviceAreas', 'dailyCapacity', 'packages', 'services', 'yearsOfExperience',
    ];

    public const REQUIRED_ON_CREATE = ['businessName', 'contactName', 'phone', 'email', 'city', 'services'];

    private const MAX_SERVICES = 50;

    private const MAX_PACKAGES = 50;

    private const MAX_AREAS = 50;

    /** @var array<string, list<string>> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $input  request body
     * @param  list<string>  $allowedKeys  others are ignored
     * @param  bool  $creating  required keys must be present
     * @param  bool  $activeServicesOnly  service ids must be active categories (signed-out registration)
     * @return array<string, mixed> normalised values for the provided keys
     */
    public static function validate(array $input, array $allowedKeys, bool $creating, bool $activeServicesOnly = false): array
    {
        return (new self)->run($input, $allowedKeys, $creating, $activeServicesOnly);
    }

    /**
     * Partner phone rule (spec § 1.5, decision 18): `+` and 8–15 digits is
     * kept; 10 digits → +91; 12 digits starting 91 → `+`; else invalid.
     */
    public static function normalizePhone(string $input): ?string
    {
        $trimmed = trim($input);
        $digits = preg_replace('/\D/', '', $trimmed) ?? '';
        $length = strlen($digits);

        if (str_starts_with($trimmed, '+')) {
            return $length >= 8 && $length <= 15 && $digits[0] !== '0' ? '+'.$digits : null;
        }
        if ($length === 10) {
            return '+91'.$digits;
        }
        if ($length === 12 && str_starts_with($digits, '91')) {
            return '+'.$digits;
        }

        return null;
    }

    public static function isEmail(string $email): bool
    {
        return strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    private function run(array $input, array $allowedKeys, bool $creating, bool $activeServicesOnly): array
    {
        $in = array_intersect_key($input, array_flip($allowedKeys));
        if ($creating) {
            foreach (self::REQUIRED_ON_CREATE as $key) {
                if (in_array($key, $allowedKeys, true) && ! array_key_exists($key, $in)) {
                    $in[$key] = null;
                }
            }
        }

        $out = [];
        foreach ($in as $key => $value) {
            $normalised = match ($key) {
                'businessName' => $this->requiredText($key, $value, 160, 'Business name is required'),
                'contactName' => $this->requiredText($key, $value, 160, 'Contact name is required'),
                'city' => $this->requiredText($key, $value, 120, 'City is required'),
                'phone' => $this->phone($value),
                'email' => $this->email($value),
                'address' => $this->optionalText($key, $value, 1000),
                'description' => $this->optionalText($key, $value, 5000),
                'yearsOfExperience' => $this->yearsOfExperience($value),
                'dailyCapacity' => $this->dailyCapacity($value),
                'services' => $this->services($value),
                'serviceAreas' => $this->serviceAreas($value),
                'location' => $this->location($value),
                'packages' => $this->packages($value),
                'relationshipManagerId' => $this->relationshipManager($value),
                'logoColor' => $this->logoColor($value),
                'commission' => $this->commission($value),
                default => null,
            };
            $out[$key] = $normalised;
        }

        $this->checkCategories($out, $activeServicesOnly);

        if ($this->errors !== []) {
            HttpError::throw(422, self::INVALID, $this->errors);
        }

        return $out;
    }

    private function fail(string $key, string $message): null
    {
        $this->errors[$key] ??= [];
        if (! in_array($message, $this->errors[$key], true)) {
            $this->errors[$key][] = $message;
        }

        return null;
    }

    private function requiredText(string $key, mixed $value, int $max, string $missing): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return $this->fail($key, $missing);
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            return $this->fail($key, "Use at most {$max} characters");
        }

        return $value;
    }

    private function optionalText(string $key, mixed $value, int $max): ?string
    {
        if ($value === null) {
            return '';
        }
        if (! is_string($value)) {
            return $this->fail($key, 'Enter text');
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            return $this->fail($key, "Use at most {$max} characters");
        }

        return $value;
    }

    private function phone(mixed $value): ?string
    {
        $e164 = is_string($value) || is_int($value) ? self::normalizePhone((string) $value) : null;

        return $e164 ?? $this->fail('phone', 'Enter a 10-digit mobile number');
    }

    private function email(mixed $value): ?string
    {
        if (! is_string($value) || ! self::isEmail(trim($value))) {
            return $this->fail('email', 'Enter a valid email');
        }

        return mb_strtolower(trim($value));
    }

    private function yearsOfExperience(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = self::int($value);
        if ($n === null || $n < 0 || $n > 100) {
            return $this->fail('yearsOfExperience', 'Enter a number of years between 0 and 100');
        }

        return $n;
    }

    private function dailyCapacity(mixed $value): ?int
    {
        $n = self::int($value);
        if ($n === null || $n < 1 || $n > 50) {
            return $this->fail('dailyCapacity', self::CAPACITY_MESSAGE);
        }

        return $n;
    }

    /** @return list<array{serviceCategoryId: string, startingPrice: int|null, description: string|null}>|null */
    private function services(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return $this->fail('services', 'Choose at least one service');
        }
        if (count($value) > self::MAX_SERVICES) {
            return $this->fail('services', 'Choose at most '.self::MAX_SERVICES.' services');
        }

        $out = [];
        foreach ($value as $item) {
            // Accept a bare id as well as { serviceCategoryId, … }.
            $item = is_string($item) ? ['serviceCategoryId' => $item] : $item;
            if (! is_array($item) || ! is_string($item['serviceCategoryId'] ?? null) || trim($item['serviceCategoryId']) === '') {
                return $this->fail('services', 'Choose a service for every row');
            }
            $id = trim($item['serviceCategoryId']);
            $price = $this->money('services', $item['startingPrice'] ?? null);
            $description = $item['description'] ?? null;
            if ($description !== null && (! is_string($description) || mb_strlen($description) > 2000)) {
                return $this->fail('services', 'Service descriptions must be text under 2000 characters');
            }
            $description = is_string($description) && trim($description) !== '' ? trim($description) : null;
            $out[$id] = ['serviceCategoryId' => $id, 'startingPrice' => $price, 'description' => $description];
        }

        return array_values($out);
    }

    /** @return list<array{city: string, radiusKm: int, placeId?: string, lat?: float, lng?: float}>|null */
    private function serviceAreas(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || count($value) > self::MAX_AREAS) {
            return $this->fail('serviceAreas', 'Add at most '.self::MAX_AREAS.' service areas');
        }

        $out = [];
        foreach ($value as $item) {
            $item = is_string($item) ? ['city' => $item] : $item;
            $city = is_array($item) && is_string($item['city'] ?? null) ? trim($item['city']) : '';
            if ($city === '' || mb_strlen($city) > 120) {
                return $this->fail('serviceAreas', 'Every service area needs a city');
            }
            $radius = $item['radiusKm'] ?? 25;
            $radius = self::int($radius);
            if ($radius === null || $radius < 1 || $radius > 500) {
                return $this->fail('serviceAreas', 'Radius must be 1–500 km');
            }
            $area = ['city' => $city, 'radiusKm' => $radius];

            $placeId = $item['placeId'] ?? null;
            if ($placeId !== null && $placeId !== '') {
                if (! is_string($placeId) || mb_strlen(trim($placeId)) > 255) {
                    return $this->fail('serviceAreas', 'Place ids must be text under 255 characters');
                }
                $area['placeId'] = trim($placeId);
            }
            [$point, $pointError] = GeoPoint::parse($item['lat'] ?? null, $item['lng'] ?? null);
            if ($pointError !== null) {
                return $this->fail('serviceAreas', $pointError);
            }
            if ($point !== null) {
                $area['lat'] = $point->lat;
                $area['lng'] = $point->lng;
            }

            // Same place twice: the later row wins (by place id, else by city name).
            $out[isset($area['placeId']) ? 'p:'.$area['placeId'] : 'c:'.mb_strtolower($city)] = $area;
        }

        return array_values($out);
    }

    /**
     * Canonical form of stored service areas (key order is not kept by
     * jsonb), so before/after comparisons see only real changes.
     *
     * @param  array<array-key, mixed>  $areas
     * @return list<array{city: string, radiusKm: int, placeId?: string, lat?: float, lng?: float}>
     */
    public static function canonicalAreas(array $areas): array
    {
        $out = [];
        foreach ($areas as $a) {
            if (! is_array($a) || ! is_string($a['city'] ?? null)) {
                continue;
            }
            $area = ['city' => $a['city'], 'radiusKm' => (int) ($a['radiusKm'] ?? 25)];
            if (is_string($a['placeId'] ?? null)) {
                $area['placeId'] = $a['placeId'];
            }
            if (is_numeric($a['lat'] ?? null) && is_numeric($a['lng'] ?? null)) {
                $area['lat'] = (float) $a['lat'];
                $area['lng'] = (float) $a['lng'];
            }
            $out[] = $area;
        }

        return $out;
    }

    /** @return array{lat: float, lng: float, placeId: string|null}|false|null false = clear */
    private function location(mixed $value): array|false|null
    {
        if ($value === null) {
            return false;
        }
        if (! is_array($value)) {
            return $this->fail('location', 'Send the location as { lat, lng, placeId? }');
        }
        [$point, $error] = GeoPoint::parse($value['lat'] ?? null, $value['lng'] ?? null);
        if ($error !== null || $point === null) {
            return $this->fail('location', $error ?? 'Send both latitude and longitude');
        }
        $placeId = $value['placeId'] ?? null;
        if ($placeId !== null && (! is_string($placeId) || mb_strlen(trim($placeId)) > 255)) {
            return $this->fail('location', 'Place ids must be text under 255 characters');
        }

        return ['lat' => $point->lat, 'lng' => $point->lng, 'placeId' => is_string($placeId) && trim($placeId) !== '' ? trim($placeId) : null];
    }

    /** @return list<array{id: string|null, serviceCategoryId: string, name: string, description: string, startingPrice: int|null}>|null */
    private function packages(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || count($value) > self::MAX_PACKAGES) {
            return $this->fail('packages', 'Add at most '.self::MAX_PACKAGES.' packages');
        }

        $out = [];
        foreach ($value as $item) {
            if (! is_array($item)) {
                return $this->fail('packages', 'Every package needs a name and a service');
            }
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $service = is_string($item['serviceCategoryId'] ?? null) ? trim($item['serviceCategoryId']) : '';
            if ($name === '' || $service === '') {
                return $this->fail('packages', 'Every package needs a name and a service');
            }
            if (mb_strlen($name) > 160) {
                return $this->fail('packages', 'Package names must be under 160 characters');
            }
            $description = $item['description'] ?? '';
            if (! is_string($description) || mb_strlen($description) > 2000) {
                return $this->fail('packages', 'Package descriptions must be text under 2000 characters');
            }
            $id = $item['id'] ?? null;
            $out[] = [
                'id' => is_string($id) && $id !== '' ? $id : null,
                'serviceCategoryId' => $service,
                'name' => $name,
                'description' => trim($description),
                'startingPrice' => $this->money('packages', $item['startingPrice'] ?? null),
            ];
        }

        return $out;
    }

    private function relationshipManager(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $ok = is_string($value) && User::query()
            ->whereKey($value)
            ->where('workspace', Workspace::Internal->value)
            ->where('status', UserStatus::Active->value)
            ->exists();

        return $ok ? $value : $this->fail('relationshipManagerId', 'Choose an active staff member');
    }

    private function logoColor(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/', $value) !== 1) {
            return $this->fail('logoColor', 'Use a colour like #C44B58');
        }

        return strtoupper($value);
    }

    /** @return array{model: CommissionModel, rateBp: int|null, fixedFee: int|null, notes: string|null, effectiveFrom: string}|null */
    private function commission(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value)) {
            return $this->fail('commission', 'Choose a commission model');
        }
        $model = is_string($value['model'] ?? null) ? CommissionModel::tryFrom($value['model']) : null;
        if ($model === null) {
            return $this->fail('commission', 'Choose a commission model');
        }

        $rate = null;
        $fee = null;
        if ($model === CommissionModel::Percentage) {
            $rate = self::int($value['rate'] ?? null);
            if ($rate === null || $rate < 0 || $rate > 10000) {
                return $this->fail('commission', 'Enter a rate between 0 and 10000 basis points');
            }
        } else {
            $fee = self::int($value['fixedFee'] ?? null);
            if ($fee === null || $fee < 0) {
                return $this->fail('commission', 'Enter the fixed fee in paise');
            }
        }

        $notes = $value['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || mb_strlen($notes) > 1000)) {
            return $this->fail('commission', 'Notes must be text under 1000 characters');
        }

        $from = $value['effectiveFrom'] ?? null;
        if ($from === null || $from === '') {
            $from = Carbon::now('Asia/Kolkata')->toDateString();
        } elseif (! is_string($from) || ! self::isDate($from)) {
            return $this->fail('commission', 'Enter the effective date as yyyy-mm-dd');
        }

        return [
            'model' => $model,
            'rateBp' => $rate,
            'fixedFee' => $fee,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            'effectiveFrom' => $from,
        ];
    }

    private function money(string $key, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = self::int($value);
        if ($n === null || $n < 0) {
            $this->fail($key, 'Prices are whole amounts in paise');

            return null;
        }

        return $n;
    }

    /**
     * Every service and package category must exist (and be active for
     * signed-out registration).
     *
     * @param  array<string, mixed>  $out
     */
    private function checkCategories(array $out, bool $activeOnly): void
    {
        /** @var array<string, string> $wanted id => error key */
        $wanted = [];
        foreach (['services', 'packages'] as $key) {
            if (! is_array($out[$key] ?? null)) {
                continue;
            }
            foreach ($out[$key] as $row) {
                if (is_array($row) && is_string($row['serviceCategoryId'] ?? null)) {
                    $wanted[$row['serviceCategoryId']] ??= $key;
                }
            }
        }
        if ($wanted === []) {
            return;
        }

        $query = DB::table('service_categories')->whereIn('id', array_keys($wanted));
        if ($activeOnly) {
            $query->where('active', true);
        }
        /** @var list<string> $found */
        $found = $query->pluck('id')->all();

        foreach ($wanted as $id => $key) {
            if (! in_array($id, $found, true)) {
                $this->fail($key, "Unknown service: {$id}");
            }
        }
    }

    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,12}$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }
}
