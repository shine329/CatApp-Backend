<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Shared\Security\BlindIndex;

/**
 * Customer phone rules (M1 spec § 1.5, decision 18):
 *
 *   - strip everything but digits (a leading `+` is remembered);
 *   - `+` followed by 8–15 digits → kept as E.164;
 *   - 10 digits → `+91` + digits;
 *   - 12 digits starting `91` → `+` + digits;
 *   - anything else is invalid.
 *
 * Lookups compare the blind index of the E.164 value, computed exactly as
 * `customer_accounts.phone_hash`, so a CRM record and a mobile identity with
 * the same number share a hash.
 */
final class CustomerPhone
{
    public const INVALID_MESSAGE = 'Enter a 10-digit mobile number';

    /** ITU-T E.164 country calling codes with one or two digits; every other code has three. */
    private const ONE_DIGIT_CODES = ['1', '7'];

    private const TWO_DIGIT_CODES = [
        '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66',
        '81', '82', '84', '86', '90', '91', '92', '93', '94', '95', '98',
    ];

    public static function normalize(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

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

    public static function hash(string $e164): string
    {
        return BlindIndex::hash($e164);
    }

    public static function lastFour(string $e164): string
    {
        return substr(preg_replace('/\D/', '', $e164) ?? '', -4);
    }

    /** Console `maskPhone`: `•••••• 1234`, or `••••` when fewer than 4 digits are known. */
    public static function mask(?string $lastFour): string
    {
        return $lastFour !== null && preg_match('/^\d{4}$/', $lastFour) === 1 ? '•••••• '.$lastFour : '••••';
    }

    /**
     * Splits an E.164 number into the app's `countryCode` and national `phone`
     * (`+919876543210` → `['+91', '9876543210']`).
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $e164): array
    {
        $digits = preg_replace('/\D/', '', $e164) ?? '';

        $ccLength = match (true) {
            in_array(substr($digits, 0, 1), self::ONE_DIGIT_CODES, true) => 1,
            in_array(substr($digits, 0, 2), self::TWO_DIGIT_CODES, true) => 2,
            default => 3,
        };

        return ['+'.substr($digits, 0, $ccLength), substr($digits, $ccLength)];
    }
}
