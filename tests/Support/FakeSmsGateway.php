<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Identity\Sms\SmsGateway;
use RuntimeException;

final class FakeSmsGateway implements SmsGateway
{
    /** @var list<array{to: string, template: string, variables: array<string, string>}> */
    public array $sent = [];

    public function send(string $phoneE164, string $template, array $variables): void
    {
        $this->sent[] = ['to' => $phoneE164, 'template' => $template, 'variables' => $variables];
    }

    public function lastCode(): string
    {
        $last = end($this->sent);
        if ($last === false) {
            throw new RuntimeException('No SMS was sent.');
        }

        return $last['variables']['code'];
    }
}
