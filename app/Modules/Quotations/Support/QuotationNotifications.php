<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Outbox;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Alerts\PartnerAlerts;
use App\Shared\Money\Money;

/**
 * Staff/partner notification types of the Quotations module (console
 * `NotificationType`, spec § 7.4), and the partner alerts (email, M3b § B2)
 * sent next to the in-app notifications. Alerts carry the service, event
 * reference, date, city and the partner's own amount — never customer data.
 */
final class QuotationNotifications
{
    public const PARTNER_RESPONSE = 'partner_response';

    public const QUOTATION_SUBMITTED = 'quotation_submitted';

    public const QUOTATION_APPROVED = 'quotation_approved';

    public const REVISION_REQUESTED = 'revision_requested';

    public const QUOTATION_CLOSED = 'quotation_closed';

    /** "Your quotation {ref} is now with the customer" (first time it is customer-visible). */
    public static function alertVisible(Quotation $q): void
    {
        $payable = PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::Active->value)->value('partner_payable');
        PartnerAlerts::send(new PartnerAlert(
            partnerId: $q->partner_id,
            type: PartnerAlert::QUOTATION_VISIBLE,
            subject: "Your quotation {$q->reference} is now with the customer",
            headline: 'CatApp approved your quotation and the customer can now see it in the CatApp app. We will let you know if they choose it.',
            lines: self::facts($q, $payable !== null ? Money::formatInr((int) $payable) : null),
            actionLabel: 'View quotation',
            actionPath: "/partner/quotations/{$q->id}",
            dedupeKey: "quotation-visible:{$q->id}",
        ));
    }

    /** "New quotation for {service}" in the customer's app, once per quotation; no partner name or price. */
    public static function notifyCustomer(Quotation $q): void
    {
        $customerId = Event::query()->whereKey($q->event_id)->value('customer_id');
        if (! is_string($customerId)) {
            return;
        }
        Outbox::toCustomer(
            'quotationPublished',
            $customerId,
            'New quotation for '.CatalogNames::service($q->service_category_id),
            'A service partner’s offer is ready to review.',
            "/events/{$q->event_id}/services/{$q->service_request_id}/quotations/{$q->id}",
            "quotation-visible:{$q->id}",
            ['eventId' => $q->event_id, 'serviceRequestId' => $q->service_request_id, 'quotationId' => $q->id],
        );
    }

    /** "Update on your quotation {ref}" (superseded: the customer chose another offer; the winner is never named). */
    public static function alertNotSelected(Quotation $q): void
    {
        PartnerAlerts::send(new PartnerAlert(
            partnerId: $q->partner_id,
            type: PartnerAlert::QUOTATION_NOT_SELECTED,
            subject: "Update on your quotation {$q->reference}",
            headline: 'The customer went ahead with another option for this service. Thank you for quoting.',
            lines: self::facts($q, null),
            actionLabel: 'View quotation',
            actionPath: "/partner/quotations/{$q->id}",
            dedupeKey: "quotation-not-selected:{$q->id}",
        ));
    }

    /** @return list<string> */
    private static function facts(Quotation $q, ?string $amount): array
    {
        $event = Event::query()->find($q->event_id, ['id', 'reference', 'date', 'location']);

        return PartnerAlert::facts(
            CatalogNames::service($q->service_category_id),
            $event?->reference,
            $event?->dateString(),
            $event?->location,
            $amount,
        );
    }
}
