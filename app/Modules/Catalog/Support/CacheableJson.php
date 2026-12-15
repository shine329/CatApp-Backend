<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public, cacheable JSON (spec § 2.3 "Caching"): `Cache-Control: public,
 * max-age=…`, a strong `ETag` over the body, and `304 Not Modified` when the
 * client's `If-None-Match` already holds it.
 */
final class CacheableJson
{
    public const MAX_AGE = 300;

    /**
     * @param  mixed  $data  wrapped in the `{ "data": … }` envelope
     * @return array{body: string, etag: string}
     */
    public static function encode(mixed $data): array
    {
        $body = json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['body' => $body, 'etag' => '"'.hash('sha256', $body).'"'];
    }

    /**
     * @param  array{body: string, etag: string}  $payload
     */
    public static function respond(Request $request, array $payload, int $maxAge = self::MAX_AGE): Response
    {
        $headers = [
            'Cache-Control' => "public, max-age={$maxAge}",
            'ETag' => $payload['etag'],
        ];

        if (self::matches($request->headers->get('If-None-Match'), $payload['etag'])) {
            return new Response('', 304, $headers);
        }

        return new Response($payload['body'], 200, $headers + ['Content-Type' => 'application/json']);
    }

    private static function matches(?string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === null || trim($ifNoneMatch) === '') {
            return false;
        }
        if (trim($ifNoneMatch) === '*') {
            return true;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            // Weak comparison (RFC 9110 § 13.1.2): proxies may add W/.
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
