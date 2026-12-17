<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Http\Admin;

use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Actions\Admin\SaveCommissionRule;
use App\Modules\Quotations\Models\CommissionRule;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `/api/v1/admin/commission-rules` (spec § 4.4, decision 3). */
final class CommissionRuleController
{
    /** `GET` — every rule: default first, then categories and partners, newest effective date first. */
    public function index(): JsonResponse
    {
        $order = ['default' => 0, 'service_category' => 1, 'partner' => 2];
        $rules = CommissionRule::query()->orderByDesc('effective_from')->orderBy('id')->get()
            ->sortBy(fn (CommissionRule $r): int => $order[$r->scope->value])
            ->values();

        return ApiResponse::data(array_values($rules->map(fn (CommissionRule $r): array => CommissionRuleResource::of($r))->all()));
    }

    /** `POST` → 201 */
    public function store(Request $request, SaveCommissionRule $save): JsonResponse
    {
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();

        return ApiResponse::created(CommissionRuleResource::of($save->create($body, self::viewer($request))));
    }

    /** `PUT /{id}` — optional If-Unmodified-Since-Version. */
    public function update(Request $request, string $id, SaveCommissionRule $save): JsonResponse
    {
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();

        return ApiResponse::data(CommissionRuleResource::of($save->update($id, $body, $request, self::viewer($request))));
    }

    private static function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
