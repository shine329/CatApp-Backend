<?php

declare(strict_types=1);

namespace App\Modules\Content\Domain;

/** `home_content_blocks.kind` (spec § 3.1). */
enum HomeBlockKind: string
{
    case HeroBanner = 'hero_banner';
    case FeaturedEvents = 'featured_events';
    case FeaturedServices = 'featured_services';
    case Inspiration = 'inspiration';
    case Promotion = 'promotion';
    case CareInfo = 'care_info';
    case Announcement = 'announcement';

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(fn (self $k): string => $k->value, self::cases());
    }
}
