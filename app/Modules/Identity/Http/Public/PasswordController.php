<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Public;

use App\Modules\Identity\Actions\ResetPassword;
use App\Modules\Identity\Actions\SendPasswordReset;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/** Console password reset, signed out (spec § 7.2, `/public/auth/password/*`). */
final class PasswordController
{
    /** `POST /public/auth/password/forgot` `{ email }` → always 200 `{ data: {} }`. */
    public function forgot(Request $request, SendPasswordReset $send): JsonResponse
    {
        $send->forgot($request->input('email'));

        return ApiResponse::data(new stdClass);
    }

    /** `POST /public/auth/password/reset` `{ token, password }` → 204. */
    public function reset(Request $request, ResetPassword $reset): JsonResponse
    {
        $reset($request->input('token'), $request->input('password'));

        return ApiResponse::noContent();
    }
}
