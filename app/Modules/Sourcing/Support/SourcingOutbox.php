<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Alerts\PartnerAlerts;

/**
 * Outbox notification types written by the Sourcing module (console
 * `NotificationType`, M2 spec § 7.4). Rows go through the M1
 * `Events\Support\Outbox` writer. M3b § B2: the partner alert (email) sent
 * next to the in-app quotation request.
 */
final class SourcingOutbox
{
    public const QUOTATION_REQUEST = 'quotation_request';

    public const PARTNER_RESPONSE = 'partner_response';

    /** "New quotation request: {service} on {date}" — service, event reference, date, city and the deadline; never the customer or venue. */
    public static function alertRequest(QuotationRequest $invitation, Event $event, string $serviceCategoryId): void
    {
        $service = CatalogNames::service($serviceCategoryId);
        $date = $event->dateString();
        $lines = PartnerAlert::facts($service, $event->reference, $date, $event->location);
        if ($invitation->deadline !== null) {
            $lines[] = 'Respond by: '.$invitation->deadline->copy()->timezone(BusinessDate::TIMEZONE)->format('j M Y, H:i').' IST';
        }

        PartnerAlerts::send(new PartnerAlert(
            partnerId: $invitation->partner_id,
            type: PartnerAlert::QUOTATION_REQUEST,
            subject: "New quotation request: {$service}".($date !== null ? ' on '.PartnerAlert::date($date) : ''),
            headline: 'CatApp would like your quotation for an event.',
            lines: $lines,
            actionLabel: 'View the request',
            actionPath: "/partner/requests/{$invitation->id}",
            dedupeKey: "quotation-request:{$invitation->id}",
        ));
    }
}
