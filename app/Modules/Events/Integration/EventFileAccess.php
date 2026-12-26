<?php

declare(strict_types=1);

namespace App\Modules\Events\Integration;

use App\Modules\Comms\Support\MessageAttachmentAccess;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Support\EventAttachments;
use App\Modules\Files\Domain\LinkedFileAccess;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Domain\InvitationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Files port (spec § 6.8):
 *
 *   - a customer may read files linked to their own events (or service
 *     requests) with visibility `customer|shared`;
 *   - a partner user may read service-request attachments with visibility
 *     `customer|partner|shared` of service requests their partner was invited
 *     to (invitation not withdrawn or expired, M2 spec § 7.6);
 *   - both may read files sent in their own conversations (M4).
 */
final class EventFileAccess implements LinkedFileAccess
{
    public const PARTNER_VISIBILITIES = ['customer', 'partner', 'shared'];

    public function canRead(Model $user, Attachment $attachment): bool
    {
        if ($user instanceof User) {
            return $this->partnerCanRead($user, $attachment);
        }
        if (! $user instanceof CustomerAccount || ! in_array($attachment->visibility, EventAttachments::CUSTOMER_VISIBILITIES, true)) {
            return false;
        }
        $customerId = Customer::query()->where('account_id', $user->id)->value('id');
        if ($customerId === null) {
            return false;
        }

        $onEvent = DB::table('event_attachments')
            ->join('events', 'events.id', '=', 'event_attachments.event_id')
            ->where('event_attachments.attachment_id', $attachment->id)
            ->where('events.customer_id', $customerId)
            ->exists();

        return $onEvent || DB::table('service_request_attachments')
            ->join('service_requests', 'service_requests.id', '=', 'service_request_attachments.service_request_id')
            ->join('events', 'events.id', '=', 'service_requests.event_id')
            ->where('service_request_attachments.attachment_id', $attachment->id)
            ->where('events.customer_id', $customerId)
            ->exists() || MessageAttachmentAccess::customer((string) $customerId, $attachment);
    }

    private function partnerCanRead(User $user, Attachment $attachment): bool
    {
        if ($user->partner_id === null || ! in_array($attachment->visibility, self::PARTNER_VISIBILITIES, true)) {
            return false;
        }
        if (MessageAttachmentAccess::partner($user->partner_id, $attachment)) {
            return true;
        }

        return DB::table('service_request_attachments')
            ->join('quotation_requests', 'quotation_requests.service_request_id', '=', 'service_request_attachments.service_request_id')
            ->where('service_request_attachments.attachment_id', $attachment->id)
            ->where('quotation_requests.partner_id', $user->partner_id)
            ->whereNotIn('quotation_requests.status', InvitationStatus::closedValues())
            ->exists();
    }
}
