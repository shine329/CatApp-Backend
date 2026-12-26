<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\App;

use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Notifications\Support\CustomerNotifications;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The customer app's notification list, `/api/v1/app/notifications`. */
final class AppNotificationController
{
    private const LIMIT = 100;

    public function __construct(private readonly AppEventAccess $access) {}

    /** `GET /app/notifications`: the latest 100, newest first. */
    public function index(Request $request): JsonResponse
    {
        $rows = $this->mine($request)?->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get() ?? collect();

        return ApiResponse::data($rows->map(function (stdClass $r): array {
            $payload = CustomerNotifications::payload($r->payload);

            return [
                'id' => (string) $r->id,
                'type' => (string) $r->type,
                'title' => (string) $r->title,
                'body' => (string) $r->body,
                'createdAt' => Carbon::parse((string) $r->created_at)->toIso8601ZuluString(),
                'read' => $r->read_at !== null,
                'deepLink' => CustomerNotifications::deepLink((string) $r->type, $r->link !== null ? (string) $r->link : null, $payload),
                'eventId' => is_string($payload['eventId'] ?? null) ? $payload['eventId'] : null,
            ];
        })->values()->all());
    }

    /** `POST /app/notifications/{id}/read` */
    public function read(Request $request, string $id): JsonResponse
    {
        $row = $this->mine($request)?->where('id', $id);
        if ($row === null || ! $row->exists()) {
            throw new HttpException(404, 'Notification not found.');
        }
        $row->whereNull('read_at')->update(['read_at' => Carbon::now()]);

        return ApiResponse::noContent();
    }

    /** `POST /app/notifications/read-all` */
    public function readAll(Request $request): JsonResponse
    {
        $this->mine($request)?->whereNull('read_at')->update(['read_at' => Carbon::now()]);

        return ApiResponse::noContent();
    }

    private function mine(Request $request): ?Builder
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');
        $customer = $this->access->customer($account);

        return $customer === null ? null : DB::table('outbox_events')
            ->where('recipient_type', 'customer')->where('recipient_id', $customer->id);
    }
}
