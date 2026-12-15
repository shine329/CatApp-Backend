<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use Illuminate\Validation\ValidationException;

/** Normalises `{countryCode, phone}` from the app into E.164. */
final class PhoneNumber
{
    public static function toE164(string $countryCode, string $phone): string
    {
        $cc = ltrim(trim($countryCode), '+');
        $digits = preg_replace('/[\s\-().]/', '', $phone) ?? '';

        if (preg_match('/^[1-9]\d{0,3}$/', $cc) !== 1) {
            throw ValidationException::withMessages(['countryCode' => ['Enter a valid country code.']]);
        }

        if ($cc === '91') {
            // Indian mobile numbers: 10 digits starting 6–9.
            if (preg_match('/^[6-9]\d{9}$/', $digits) !== 1) {
                throw ValidationException::withMessages(['phone' => ['Enter a 10-digit mobile number.']]);
            }
        } elseif (preg_match('/^\d{6,14}$/', $digits) !== 1 || strlen($cc.$digits) > 15) {
            throw ValidationException::withMessages(['phone' => ['Enter a valid mobile number.']]);
        }

        return '+'.$cc.$digits;
    }
}
