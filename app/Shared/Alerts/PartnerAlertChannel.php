<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

/**
 * A delivery channel for partner alerts (M3b § B1). Register an
 * implementation under `catapp.partner_alerts.drivers` and list its name in
 * `PARTNER_ALERT_CHANNELS`; e.g. a future `WhatsAppChannel` uses the
 * recipients' phones.
 */
interface PartnerAlertChannel
{
    /** Name used in `PARTNER_ALERT_CHANNELS` and `partner_alert_log.channel`. */
    public function name(): string;

    /**
     * Delivers the alert; returns how many recipients it was sent to (0 =
     * nothing to send on this channel). Throws on failure.
     *
     * @param  list<PartnerAlertRecipient>  $recipients
     */
    public function send(PartnerAlert $alert, array $recipients): int;
}
