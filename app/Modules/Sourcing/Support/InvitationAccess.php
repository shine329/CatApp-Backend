<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Models\QuotationRequest;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff access to invitations (M2 spec § 4): an invitation inherits its
 * event's `canSeeEvent`; unknown or invisible → 404 "Quotation request not
 * found." (the record's own message). Also the shared lookups the Sourcing
 * actions need.
 */
final class InvitationAccess
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return array{0: QuotationRequest, 1: Event} the invitation (optionally locked) and its event */
    public function findOrFail(string $id, User $viewer, bool $lock = false): array
    {
        $query = QuotationRequest::query()->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $inv = $query->first();
        $event = $inv !== null ? Event::query()->find($inv->event_id) : null;
        if ($inv === null || $event === null || ! $this->visibility->canSee($viewer, $event)) {
            throw new HttpException(404, QuotationRequest::NOT_FOUND);
        }

        return [$inv, $event];
    }

    /** Latest requirement revision of a service request (1 when none). */
    public static function latestRevision(string $serviceRequestId): int
    {
        return max(1, (int) DB::table('requirement_revisions')->where('service_request_id', $serviceRequestId)->max('version'));
    }

    /**
     * Active users of a partner (notification recipients).
     *
     * @return list<string>
     */
    public static function partnerUsers(string $partnerId): array
    {
        /** @var list<string> $ids */
        $ids = User::query()->where('partner_id', $partnerId)->where('status', UserStatus::Active->value)->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    public static function businessName(string $partnerId): string
    {
        $name = DB::table('service_partners')->where('id', $partnerId)->value('business_name');

        return is_string($name) ? $name : 'Unknown partner';
    }

    public static function partnerReference(string $partnerId): string
    {
        $ref = DB::table('service_partners')->where('id', $partnerId)->value('reference');

        return is_string($ref) ? $ref : $partnerId;
    }
}
