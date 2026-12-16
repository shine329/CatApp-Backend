<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Admin;

use App\Modules\Identity\Actions\CreateUserWithPassword;
use App\Modules\Identity\Actions\DeleteUser;
use App\Modules\Identity\Actions\InviteUser;
use App\Modules\Identity\Actions\ResendInvitation;
use App\Modules\Identity\Actions\ResetUserMfa;
use App\Modules\Identity\Actions\SendPasswordReset;
use App\Modules\Identity\Actions\SetUserStatus;
use App\Modules\Identity\Actions\UpdateUser;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Http\Console\UserResource;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Concurrency\VersionCheck;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff user management (`users.manage`, spec § 7.2). Partner logins are
 * listed too (workspace filter); they are created through partner onboarding.
 */
final class UserController
{
    /** `GET /admin/users` — paginated `UserRow`; `search` (name/email), `status`, `workspace`. */
    public function index(Request $request): JsonResponse
    {
        $q = ListQuery::from($request);
        $query = User::query();

        if ($q->search !== null) {
            $like = '%'.addcslashes(mb_strtolower($q->search), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
        }
        $statuses = array_values(array_filter($q->list('status'), fn (string $s): bool => UserStatus::tryFrom($s) !== null));
        if ($q->list('status') !== []) {
            $query->whereIn('status', $statuses === [] ? [''] : $statuses);
        }
        $workspaces = array_values(array_filter($q->list('workspace'), fn (string $s): bool => Workspace::tryFrom($s) !== null));
        if ($q->list('workspace') !== []) {
            $query->whereIn('workspace', $workspaces === [] ? [''] : $workspaces);
        }

        $q->applySort($query, [
            'name' => 'name',
            'email' => 'email',
            'status' => 'status',
            'workspace' => 'workspace',
            'createdAt' => 'created_at',
            'lastActiveAt' => 'last_active_at',
        ], 'name', 'asc');
        $query->orderBy('id');

        $page = $q->paginate($query);
        /** @var list<User> $users */
        $users = array_values($page->items());

        return new JsonResponse([
            'data' => UserRows::build($users),
            'meta' => ApiResponse::meta($page),
        ]);
    }

    /** `POST /admin/users/invitations` → 201 `{ user, devInviteToken? }`. */
    public function invite(Request $request, InviteUser $invite): JsonResponse
    {
        $result = $invite(self::actor($request), $request->all());

        $data = ['user' => (new UserResource($result['user']->refresh()))->toArray($request)];
        if (app()->environment('local')) {
            $data['devInviteToken'] = $result['token'];
        }

        return ApiResponse::created($data);
    }

    /** `POST /admin/users` — an active staff user with an admin-chosen starting password. */
    public function store(Request $request, CreateUserWithPassword $create): JsonResponse
    {
        $user = $create(self::actor($request), $request->all());

        return ApiResponse::created(['user' => (new UserResource($user->refresh()))->toArray($request)]);
    }

    /** `PATCH /admin/users/{id}` — optional If-Unmodified-Since-Version. */
    public function update(Request $request, string $id, UpdateUser $update): JsonResponse
    {
        $user = self::find($id);
        VersionCheck::assert($request, $user);

        $user = $update(self::actor($request), $user, $request->all());

        return ApiResponse::data(new UserResource($user->refresh()));
    }

    /** `POST /admin/users/{id}/status` `{ status, reason }`. */
    public function status(Request $request, string $id, SetUserStatus $set): JsonResponse
    {
        $user = $set(self::actor($request), self::find($id), $request->input('status'), $request->input('reason'));

        return ApiResponse::data(new UserResource($user));
    }

    /** `DELETE /admin/users/{id}` `{ reason }` → 204. */
    public function destroy(Request $request, string $id, DeleteUser $delete): JsonResponse
    {
        $delete(self::actor($request), self::find($id), $request->input('reason'));

        return ApiResponse::noContent();
    }

    /** `POST /admin/users/{id}/password-reset` → 204 (200 `{ devResetToken }` in `local`). */
    public function passwordReset(Request $request, string $id, SendPasswordReset $send): JsonResponse
    {
        $token = $send(self::actor($request), self::find($id));

        return app()->environment('local') ? ApiResponse::data(['devResetToken' => $token]) : ApiResponse::noContent();
    }

    /** `POST /admin/users/{id}/mfa-reset` `{ reason }` → 204. */
    public function mfaReset(Request $request, string $id, ResetUserMfa $reset): JsonResponse
    {
        $reset(self::actor($request), self::find($id), $request->input('reason'));

        return ApiResponse::noContent();
    }

    /** `POST /admin/users/{id}/invitations` — resend → 204 (200 `{ devInviteToken }` in `local`). */
    public function resendInvitation(Request $request, string $id, ResendInvitation $resend): JsonResponse
    {
        $token = $resend(self::actor($request), self::find($id));

        return app()->environment('local') ? ApiResponse::data(['devInviteToken' => $token]) : ApiResponse::noContent();
    }

    private static function find(string $id): User
    {
        $user = strlen($id) === 26 ? User::query()->find($id) : null;
        abort_if($user === null, 404, 'User not found.');

        return $user;
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
