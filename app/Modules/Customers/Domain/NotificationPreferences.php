<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/**
 * App notification switches stored with the profile until M4's
 * `/app/notifications/preferences` takes over (M1 spec § 4.1, § 4.4).
 */
final class NotificationPreferences
{
    public const DEFAULTS = [
        'quotations' => true,
        'bookings' => true,
        'payments' => true,
        'messages' => true,
        'checklistReminders' => true,
        'eventReminders' => true,
        'collaboration' => true,
        'promotions' => false,
    ];

    /**
     * Known keys only, defaults for missing ones.
     *
     * @param  array<array-key, mixed>|null  $stored
     * @return array<string, bool>
     */
    public static function resolve(?array $stored): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = $stored[$key] ?? null;
            $out[$key] = is_bool($value) ? $value : $default;
        }

        return $out;
    }
}
