<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

use Illuminate\Support\Facades\Mail;

/**
 * Partner alerts by email (Resend in production, `MAIL_MAILER`). One
 * message per recipient, so addresses are never shared between recipients.
 */
final class EmailChannel implements PartnerAlertChannel
{
    public function name(): string
    {
        return 'email';
    }

    public function send(PartnerAlert $alert, array $recipients): int
    {
        $link = PartnerAlerts::link($alert->actionPath);
        $sent = 0;
        $seen = [];
        foreach ($recipients as $r) {
            $email = $r->email !== null ? strtolower(trim($r->email)) : '';
            if ($email === '' || isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            Mail::to($email)->send(new PartnerAlertMail($alert, $r->name, $link));
            $sent++;
        }

        return $sent;
    }
}
