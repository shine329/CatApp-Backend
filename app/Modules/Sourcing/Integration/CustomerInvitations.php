<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Integration;

use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Sourcing\Domain\InvitationStatus;
use App\Modules\Sourcing\Models\QuotationRequest;

/**
 * The partners invited to quote for each of an event's services, as the
 * customer app shows them (`ServiceRequest.invitations`). Withdrawn
 * invitations are left out; the partner's own steps are summarised as
 * `invited` | `quoted` | `declined` | `expired`.
 */
final class CustomerInvitations
{
    /** @return array<string, list<array{partnerId: string, partnerName: string, status: string, invitedAt: string, invitedByYou: bool}>> by service request id */
    public static function byServiceRequest(string $eventId): array
    {
        $invitations = QuotationRequest::query()
            ->where('event_id', $eventId)
            ->where('status', '!=', InvitationStatus::WithdrawnByAdmin->value)
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get();
        if ($invitations->isEmpty()) {
            return [];
        }
        $names = ServicePartner::query()
            ->whereIn('id', $invitations->pluck('partner_id')->unique()->values()->all())
            ->pluck('business_name', 'id');

        $out = [];
        foreach ($invitations as $inv) {
            $out[$inv->service_request_id][] = [
                'partnerId' => $inv->partner_id,
                'partnerName' => (string) ($names[$inv->partner_id] ?? 'Partner'),
                'status' => self::status($inv->status),
                'invitedAt' => $inv->sent_at->toIso8601ZuluString(),
                'invitedByYou' => $inv->invited_by_customer_id !== null,
            ];
        }

        return $out;
    }

    private static function status(InvitationStatus $s): string
    {
        return match ($s) {
            InvitationStatus::Quoted => 'quoted',
            InvitationStatus::Declined => 'declined',
            InvitationStatus::Expired => 'expired',
            default => 'invited',
        };
    }
}
