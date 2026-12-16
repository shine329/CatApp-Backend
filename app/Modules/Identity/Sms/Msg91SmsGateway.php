<?php

declare(strict_types=1);

namespace App\Modules\Identity\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * MSG91 driver (design § 2): sends through the MSG91 Flow API with a
 * DLT-registered template. Each CatApp template key (e.g. `otp`) maps to an
 * MSG91 template id and to the names of that template's variables:
 *
 *   'templates' => ['otp' => ['id' => '65f…', 'vars' => ['code' => 'otp']]]
 *
 * sends `{template_id: '65f…', recipients: [{mobiles: '9198…', otp: '123456'}]}`.
 * Message contents (codes) are never logged.
 */
final class Msg91SmsGateway implements SmsGateway
{
    /**
     * @param  array<string, array{id: ?string, vars: array<string, string>}>  $templates
     */
    public function __construct(
        private readonly string $authKey,
        private readonly array $templates,
        private readonly string $endpoint = 'https://control.msg91.com/api/v5/flow',
        private readonly int $timeoutSeconds = 10,
    ) {
        if ($authKey === '') {
            throw new RuntimeException('SMS_DRIVER=msg91 needs MSG91_AUTH_KEY.');
        }
    }

    public function send(string $phoneE164, string $template, array $variables): void
    {
        $config = $this->templates[$template] ?? null;
        if ($config === null || ($config['id'] ?? '') === '') {
            throw new RuntimeException("No MSG91 template id is set for the `{$template}` SMS.");
        }

        $recipient = ['mobiles' => ltrim($phoneE164, '+')];
        foreach ($variables as $name => $value) {
            $recipient[$config['vars'][$name] ?? $name] = $value;
        }

        try {
            $response = Http::withHeaders(['authkey' => $this->authKey])
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->post($this->endpoint, [
                    'template_id' => $config['id'],
                    'short_url' => '0',
                    'recipients' => [$recipient],
                ]);
        } catch (ConnectionException $e) {
            Log::warning('MSG91 could not be reached', ['template' => $template, 'error' => $e->getMessage()]);

            throw new SmsNotSent;
        }

        $type = $response->json('type');
        if ($response->failed() || (is_string($type) && strtolower($type) === 'error')) {
            Log::warning('MSG91 refused the SMS', [
                'template' => $template,
                'status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            throw new SmsNotSent;
        }
    }
}
