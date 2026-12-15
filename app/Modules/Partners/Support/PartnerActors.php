<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;

/** Actor naming for history and activity rows (spec § 1.7). */
final class PartnerActors
{
    public const SELF_REGISTRATION = 'Partner (self-registration)';

    public const SYSTEM = 'CatApp system';

    /** `staff|partner|system`. */
    public static function kind(?User $actor): string
    {
        return match (true) {
            $actor === null => 'system',
            $actor->isPartnerUser() => 'partner',
            default => 'staff',
        };
    }

    /** User name for staff; the business name for a partner user (spec § 1.7). */
    public static function name(?User $actor, ?ServicePartner $partner = null): string
    {
        if ($actor === null) {
            return self::SYSTEM;
        }

        return $actor->isPartnerUser() && $partner !== null ? $partner->business_name : $actor->name;
    }
}
