<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Server-side cache of the three public catalogue responses (body + ETag).
 * Every catalogue write calls `flushAfterCommit()`, so the next request
 * rebuilds from the database; the TTL is only a safety net.
 */
final class PublicCatalogCache
{
    public const EVENT_CATEGORIES = 'event-categories';

    public const SERVICE_CATEGORIES = 'service-categories';

    public const FORM_SCHEMAS = 'form-schemas';

    private const TTL_SECONDS = 3600;

    /**
     * @param  Closure(): mixed  $build  returns the `data` value
     * @return array{body: string, etag: string}
     */
    public static function remember(string $name, Closure $build): array
    {
        /** @var array{body: string, etag: string} $payload */
        $payload = Cache::remember(self::key($name), self::TTL_SECONDS, fn (): array => CacheableJson::encode($build()));

        return $payload;
    }

    public static function flush(): void
    {
        foreach ([self::EVENT_CATEGORIES, self::SERVICE_CATEGORIES, self::FORM_SCHEMAS] as $name) {
            Cache::forget(self::key($name));
        }
    }

    /** Flushes once the surrounding transaction commits (at once when there is none). */
    public static function flushAfterCommit(): void
    {
        DB::afterCommit(fn () => self::flush());
    }

    private static function key(string $name): string
    {
        return 'catapp:public-catalog:'.$name;
    }
}
