<?php

declare(strict_types=1);

namespace App\Modules\Customers\Support;

use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Domain\LeadSource;

/**
 * Field rules for staff create/edit (M1 spec § 4.3, mock `createCustomer`),
 * shared with the Events module's "create on behalf" (`newCustomer`). Fails
 * with `422 "Please correct the highlighted fields."` and camelCase field keys.
 *
 * @phpstan-type AddressInput array{id: string|null, label: string, line1: string, line2: string|null, city: string, state: string, postalCode: string|null}
 * @phpstan-type Fields array{name?: string, phone?: string, email?: string|null, city?: string, leadSource?: LeadSource, preferences?: list<string>, status?: CustomerStatus, addresses?: list<AddressInput>}
 * @phpstan-type NewFields array{name: string, phone: string, email: string|null, city: string, leadSource: LeadSource, preferences?: list<string>}
 */
final class CustomerFields
{
    public const EMAIL_PATTERN = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/u';

    public const MAX_PREFERENCES = 30;

    public const MAX_ADDRESSES = 10;

    /**
     * Full (non-partial) validation for a new customer: `name`, `phone`,
     * `email`, `city` and `leadSource`, plus `preferences` when asked for.
     * Each listed field is either valid and present in the result or makes
     * `validate()` throw (`email` is null when blank), so these keys are
     * always set.
     *
     * @param  array<array-key, mixed>  $input
     * @return NewFields
     */
    public static function validateNew(array $input, bool $withPreferences = false): array
    {
        $fields = ['name', 'phone', 'email', 'city', 'leadSource'];
        if ($withPreferences) {
            $fields[] = 'preferences';
        }

        /** @var NewFields $out */
        $out = self::validate($input, $fields);

        return $out;
    }

    /**
     * Validates the listed fields of `$input`. With `$partial`, absent keys are
     * skipped (PATCH); otherwise `name`, `phone`, `city` and `leadSource` are
     * required.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $fields
     * @return Fields
     */
    public static function validate(array $input, array $fields, bool $partial = false): array
    {
        $errors = [];
        $out = [];
        $has = fn (string $k): bool => in_array($k, $fields, true) && (! $partial || array_key_exists($k, $input));

        if ($has('name')) {
            $name = self::text($input['name'] ?? null);
            if ($name === '') {
                $errors['name'] = ['Name is required'];
            } elseif (mb_strlen($name) > 120) {
                $errors['name'] = ['Use at most 120 characters'];
            } else {
                $out['name'] = $name;
            }
        }

        if ($has('phone')) {
            $raw = $input['phone'] ?? null;
            $phone = is_string($raw) && strlen($raw) <= 32 ? CustomerPhone::normalize($raw) : null;
            if ($phone === null) {
                $errors['phone'] = [CustomerPhone::INVALID_MESSAGE];
            } else {
                $out['phone'] = $phone;
            }
        }

        if ($has('email')) {
            $raw = $input['email'] ?? null;
            $email = self::text($raw);
            if ($raw !== null && ! is_string($raw)) {
                $errors['email'] = ['Enter a valid email'];
            } elseif ($email === '') {
                $out['email'] = null;
            } elseif (mb_strlen($email) > 254 || preg_match(self::EMAIL_PATTERN, $email) !== 1) {
                $errors['email'] = ['Enter a valid email'];
            } else {
                $out['email'] = $email;
            }
        }

        if ($has('city')) {
            $city = self::text($input['city'] ?? null);
            if ($city === '') {
                $errors['city'] = ['City is required'];
            } elseif (mb_strlen($city) > 120) {
                $errors['city'] = ['Use at most 120 characters'];
            } else {
                $out['city'] = $city;
            }
        }

        if ($has('leadSource')) {
            $source = is_string($input['leadSource'] ?? null) ? LeadSource::tryFrom($input['leadSource']) : null;
            if ($source === null) {
                $errors['leadSource'] = ['Choose a lead source'];
            } else {
                $out['leadSource'] = $source;
            }
        }

        if ($has('preferences')) {
            $prefs = self::preferences($input['preferences'] ?? []);
            if ($prefs === null) {
                $errors['preferences'] = ['Use up to '.self::MAX_PREFERENCES.' preferences of at most 60 characters'];
            } else {
                $out['preferences'] = $prefs;
            }
        }

        if ($has('status')) {
            $status = $input['status'] ?? null;
            if (! is_string($status) || ! in_array($status, CustomerStatus::editable(), true)) {
                $errors['status'] = ['Choose lead, active or inactive'];
            } else {
                $out['status'] = CustomerStatus::from($status);
            }
        }

        if ($has('addresses')) {
            [$addresses, $addressErrors] = self::addresses($input['addresses'] ?? []);
            $errors = [...$errors, ...$addressErrors];
            if ($addressErrors === []) {
                $out['addresses'] = $addresses;
            }
        }

        if ($errors !== []) {
            throw ErrorResponse::invalid($errors);
        }

        /** @var Fields $out */
        return $out;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** @return list<string>|null */
    private static function preferences(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || mb_strlen(trim($item)) > 60) {
                return null;
            }
            $item = trim($item);
            if ($item !== '' && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return count($out) <= self::MAX_PREFERENCES ? $out : null;
    }

    /**
     * Accepts the console shape (`pincode`) and the app shape (`postalCode`, `line2`).
     *
     * @return array{0: list<AddressInput>, 1: array<string, list<string>>}
     */
    public static function addresses(mixed $value): array
    {
        if ($value === null) {
            return [[], []];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return [[], ['addresses' => ['Send a list of addresses']]];
        }
        if (count($value) > self::MAX_ADDRESSES) {
            return [[], ['addresses' => ['Save at most '.self::MAX_ADDRESSES.' addresses']]];
        }

        $out = [];
        $errors = [];
        foreach ($value as $i => $a) {
            if (! is_array($a)) {
                $errors["addresses.{$i}"] = ['Enter the address'];

                continue;
            }
            $label = self::text($a['label'] ?? null);
            $line1 = self::text($a['line1'] ?? null);
            $line2 = self::text($a['line2'] ?? null);
            $city = self::text($a['city'] ?? null);
            $state = self::text($a['state'] ?? null);
            $postal = self::text($a['postalCode'] ?? $a['pincode'] ?? null);
            $id = $a['id'] ?? null;

            $checks = [
                'label' => [$label, 60, false],
                'line1' => [$line1, 200, true],
                'line2' => [$line2, 200, false],
                'city' => [$city, 120, true],
                'state' => [$state, 120, false],
                'postalCode' => [$postal, 12, false],
            ];
            foreach ($checks as $field => [$v, $max, $required]) {
                if ($required && $v === '') {
                    $errors["addresses.{$i}.{$field}"] = ['This field is required'];
                } elseif (mb_strlen($v) > $max) {
                    $errors["addresses.{$i}.{$field}"] = ["Use at most {$max} characters"];
                }
            }

            $out[] = [
                'id' => is_string($id) && $id !== '' ? $id : null,
                'label' => $label === '' ? 'Address' : $label,
                'line1' => $line1,
                'line2' => $line2 === '' ? null : $line2,
                'city' => $city,
                'state' => $state,
                'postalCode' => $postal === '' ? null : $postal,
            ];
        }

        return [$out, $errors];
    }
}
