<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\ChangeRequestStatus;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Identity\Models\User;
use App\Shared\StateMachine\StateMachine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/booking-change-requests/{id}/start-review` (M3 spec § 4.3).
 * `bookings.manage`. `submitted` → `in_review` (else 409 `This change
 * request cannot move from "…" to "in review".`); the customer sees "In
 * review". Audit `booking.change_request_review_started`, internal activity;
 * the booking's version moves.
 */
final class StartChangeRequestReview
{
    public function __invoke(Request $request, string $id, User $actor): void
    {
        DB::transaction(function () use ($request, $id, $actor): void {
            [$change, $booking] = ChangeRequestWrite::open($request, $id, $actor);
            StateMachine::assert(ChangeRequestStatus::ENTITY, $change->status, ChangeRequestStatus::InReview);
            $change->status = ChangeRequestStatus::InReview;
            $change->save();
            BookingLifecycle::bumpVersion($booking);

            Audit::record('booking.change_request_review_started', $change, before: ['status' => ChangeRequestStatus::Submitted->value], after: ['status' => ChangeRequestStatus::InReview->value], actor: $actor, entityLabel: $booking->reference);
            BookingEffects::activity($booking, "Reviewing the customer's {$change->type->value} request for {$booking->reference}", null, BookingActor::staff($actor));
        });
    }
}
