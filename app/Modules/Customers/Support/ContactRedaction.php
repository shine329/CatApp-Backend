<?php

declare(strict_types=1);

namespace App\Modules\Customers\Support;

use App\Modules\Customers\Domain\CustomerPhone;

/**
 * Masked contact values for audit entries and staff notes, which are readable
 * by staff who may lack `customers.contact.view` (M1 spec § 4.3 "consider masking").
 */
final class ContactRedaction
{
    public static function phone(?string $e164): ?string
    {
        return $e164 === null ? null : CustomerPhone::mask(CustomerPhone::lastFour($e164));
    }

    public static function email(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '•••';
        }

        return mb_substr($email, 0, 1).'•••'.substr($email, $at);
    }
}
