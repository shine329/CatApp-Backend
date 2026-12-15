<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/** How a customer first reached CatApp (M1 spec § 10, console `LeadSource`). */
enum LeadSource: string
{
    case MobileApp = 'mobile_app';
    case Phone = 'phone';
    case Whatsapp = 'whatsapp';
    case Instagram = 'instagram';
    case Website = 'website';
    case Referral = 'referral';
    case WalkIn = 'walk_in';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
