<?php

declare(strict_types=1);

namespace App\Shared\Http\Responses;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The response envelope from design § 5.2:
 *   single resource or plain list  → { "data": … }
 *   paginated list                 → { "data": [], "meta": { currentPage, perPage, total, lastPage } }
 *
 * Field names inside `data` are camelCase; resources build them explicitly from
 * allow-lists (design § 4), so there is no automatic key conversion that could
 * rewrite map keys such as ids.
 */
final class ApiResponse
{
    public static function data(mixed $data, int $status = 200): JsonResponse
    {
        if ($data instanceof JsonResource) {
            $data = $data->resolve(request());
        }

        return new JsonResponse(['data' => $data], $status);
    }

    public static function created(mixed $data): JsonResponse
    {
        return self::data($data, 201);
    }

    public static function noContent(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }

    /**
     * @template TItem
     *
     * @param  LengthAwarePaginator<int, TItem>  $page
     * @param  callable(TItem): array<string, mixed>  $map
     */
    public static function paginated(LengthAwarePaginator $page, callable $map): JsonResponse
    {
        $items = [];
        foreach ($page->items() as $item) {
            $items[] = $map($item);
        }

        return new JsonResponse([
            'data' => $items,
            'meta' => self::meta($page),
        ]);
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $page
     * @return array{currentPage: int, perPage: int, total: int, lastPage: int}
     */
    public static function meta(LengthAwarePaginator $page): array
    {
        return [
            'currentPage' => $page->currentPage(),
            'perPage' => $page->perPage(),
            'total' => $page->total(),
            'lastPage' => $page->lastPage(),
        ];
    }
}
