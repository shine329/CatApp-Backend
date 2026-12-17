<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Http\Admin;

use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Actions\AnswerPartnerQuestion;
use App\Modules\Sourcing\Actions\FollowUpInvitation;
use App\Modules\Sourcing\Actions\SendQuotationRequests;
use App\Modules\Sourcing\Actions\WithdrawInvitation;
use App\Modules\Sourcing\Queries\EligiblePartners;
use App\Modules\Sourcing\Queries\OverdueInvitations;
use App\Shared\Http\Query\ListQuery;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff sourcing endpoints (M2 spec § 4.2): eligibility, invitations, overdue list. */
final class InvitationController
{
    /** `GET /admin/service-requests/{id}/eligible-partners` */
    public function eligible(Request $request, string $id, EligiblePartners $query): JsonResponse
    {
        return ApiResponse::data($query($id, self::viewer($request)));
    }

    /** `POST /admin/service-requests/{id}/invitations` `{partnerIds, deadline}` → `{sent, skipped}`. */
    public function send(Request $request, string $id, SendQuotationRequests $send): JsonResponse
    {
        return ApiResponse::data($send($id, $request->input('partnerIds'), $request->input('deadline'), self::viewer($request)));
    }

    /** `POST /admin/invitations/{id}/withdraw` `{reason}` → 204. */
    public function withdraw(Request $request, string $id, WithdrawInvitation $withdraw): JsonResponse
    {
        $withdraw($id, $request->input('reason'), self::viewer($request));

        return ApiResponse::noContent();
    }

    /** `POST /admin/invitations/{id}/follow-up` `{note}` → 204. */
    public function followUp(Request $request, string $id, FollowUpInvitation $followUp): JsonResponse
    {
        $followUp($id, $request->input('note'), self::viewer($request));

        return ApiResponse::noContent();
    }

    /** `POST /admin/invitations/{id}/answer` `{answer}` → 204. */
    public function answer(Request $request, string $id, AnswerPartnerQuestion $answer): JsonResponse
    {
        $answer($id, $request->input('answer'), self::viewer($request));

        return ApiResponse::noContent();
    }

    /** `GET /admin/quotation-requests/overdue` (paginated `OverdueInvitationRow`). */
    public function overdue(Request $request, OverdueInvitations $query): JsonResponse
    {
        $result = $query(ListQuery::from($request), self::viewer($request));

        return new JsonResponse(['data' => $result['rows'], 'meta' => ApiResponse::meta($result['page'])]);
    }

    private static function viewer(Request $request): User
    {
        $user = $request->user('staff');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }
}
