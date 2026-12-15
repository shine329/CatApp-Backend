<?php

declare(strict_types=1);

namespace App\Modules\Identity\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Local-development driver: writes the message to the `sms` log channel
 * (storage/logs/sms.log) instead of sending it. Never use outside local.
 */
final class LogSmsGateway implements SmsGateway
{
    public function send(string $phoneE164, string $template, array $variables): void
    {
        Log::channel('sms')->info('SMS (log driver, not sent)', [
            'to' => $phoneE164,
            'template' => $template,
            'variables' => $variables,
        ]);
    }
}
