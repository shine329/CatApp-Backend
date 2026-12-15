<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/** Avatar colours for invited staff (mock `inviteUser` COLORS, index = user count mod 7). */
final class AvatarPalette
{
    public const COLORS = ['#C44B58', '#7C6FD6', '#2F8F83', '#B7791F', '#3B82F6', '#E0876A', '#9D4EDD'];

    public static function pick(int $n): string
    {
        return self::COLORS[$n % count(self::COLORS)];
    }
}
