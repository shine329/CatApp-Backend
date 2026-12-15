<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

/** Mobile `VenueKind`; the app sends `needSuggestions` today (spec § 11 M13), accepted as an alias. */
enum VenueKind: string
{
    case Home = 'home';
    case Booked = 'booked';
    case NeedSuggestions = 'need_suggestions';
    case Other = 'other';
    case Undecided = 'undecided';

    public static function parse(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        return $value === 'needSuggestions' ? self::NeedSuggestions : self::tryFrom($value);
    }
}
