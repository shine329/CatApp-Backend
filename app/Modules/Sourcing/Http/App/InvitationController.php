<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Http\App;

use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Sourcing\Actions\InvitePartnersFromApp;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Customer app: invite partners to quote for a service of the customer's event. */
final class InvitationController
{
    /** `POST /app/service-requests/{id}/invitations` `{partnerIds}` → `{sent, skipped}`. */
    public function send(Request $request, string $id, InvitePartnersFromApp $invite): JsonResponse
    {
        $account = $request->user('customer');
        abort_unless($account instanceof CustomerAccount, 401, 'Unauthenticated.');

        return ApiResponse::data($invite($account, $id, $request->input('partnerIds')));
    }
}
