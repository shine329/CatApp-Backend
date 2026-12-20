<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Http\Admin;

use App\Modules\Bookings\Queries\BookingList;
use App\Modules\Bookings\Support\BookingAccess;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Staff booking reads, `/api/v1/admin/bookings` (M3 spec § 4.3). WP-A adds the actions. */
final class BookingController
{
    /** `GET /admin/bookings` → `Page<BookingRow>`. */
    public function index(Request $request, BookingList $list): JsonResponse
    {
        [$page, $rows] = $list->paginate(ListQuery::from($request), self::viewer($request));

        return new JsonResponse(['data' => $rows, 'meta' => ApiResponse::meta($page)]);
    }

    /** `GET /admin/bookings/{id}` → `BookingDetail`. */
    public function show(Request $request, string $id): JsonResponse
    {
        $viewer = self::viewer($request);

        return ApiResponse::data(BookingPresenter::detail(BookingAccess::forStaff($viewer, $id), $viewer));
    }

    public static function viewer(Request $request): User
    {
        $user = $request->user('staff');
        if (! $user instanceof User) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        return $user;
    }
}
