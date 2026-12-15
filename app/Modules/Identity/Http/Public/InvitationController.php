<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Public;

use App\Modules\Identity\Actions\AcceptInvitation;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Identity\Support\Invitations;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Invitation pages, signed out (spec § 7.2, `/public/auth/invitations/*`). */
final class InvitationController
{
    /** `GET /public/auth/invitations/{token}` → `{ email, name, roles: role names }`. */
    public function show(string $token): JsonResponse
    {
        $invitation = Invitations::findUsable($token);
        if ($invitation === null) {
            HttpError::throw(410, 'This invitation has expired. Ask your administrator to send a new one.');
        }
        $user = $invitation->user;

        return ApiResponse::data([
            'email' => $user->email,
            'name' => $user->name,
            'roles' => $user->roles()->orderBy('name')->pluck('name')->all(),
        ]);
    }

    /** `POST /public/auth/invitations/{token}/accept` `{ password, name? }` → 204. */
    public function accept(Request $request, string $token, AcceptInvitation $accept): JsonResponse
    {
        $accept($token, $request->input('password'), $request->input('name'));

        return ApiResponse::noContent();
    }
}
