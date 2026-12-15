<?php

declare(strict_types=1);

namespace App\Modules\Identity\Sms;

/**
 * Outbound SMS (design § 2: MSG91 with DLT templates, behind this interface).
 * M0 ships the `log` driver for local use; the MSG91 driver lands with the
 * notifications work (M4) once the DLT templates are registered.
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
