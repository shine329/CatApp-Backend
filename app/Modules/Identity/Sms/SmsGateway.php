<?php

declare(strict_types=1);

namespace App\Modules\Identity\Sms;

/**
 * Outbound SMS (design § 2: MSG91 with DLT templates, behind this interface).
 * Drivers: `log` (local, nothing sent) and `msg91` (Msg91SmsGateway).
 * Implementations throw SmsNotSent when the provider is down or refuses.
 */
interface SmsGateway
{
    /**
     * @param  string  $phoneE164  e.g. +919876543210
     * @param  string  $template  template key, e.g. `otp`
     * @param  array<string, string>  $variables
     */
    public function send(string $phoneE164, string $template, array $variables): void;
}
