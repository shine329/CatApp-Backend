<?php

declare(strict_types=1);

use App\Modules\Identity\Mail\InvitationMail;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Facades\Mail;

// MAIL_MAILER=resend + RESEND_KEY: invitation and password-reset emails go out
// through Resend's HTTP API (Railway limits outgoing SMTP on some plans).

it('builds the Resend transport from MAIL_MAILER=resend and RESEND_KEY', function () {
    config(['mail.default' => 'resend', 'services.resend.key' => 're_test_not_a_real_key']);

    expect(Mail::mailer('resend')->getSymfonyTransport())->toBeInstanceOf(ResendTransport::class);
});

it('puts the console invite link in the invitation email', function () {
    config(['console.url' => 'https://catapp-console.example.test']);

    $html = (new InvitationMail('Priya', 'https://catapp-console.example.test/invite/abc123', false))->render();

    expect($html)->toContain('https://catapp-console.example.test/invite/abc123')
        ->and($html)->toContain('Priya');
});
