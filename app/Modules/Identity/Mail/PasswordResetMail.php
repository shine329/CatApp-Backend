<?php

declare(strict_types=1);

namespace App\Modules\Identity\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Password-reset link for a console user (M1 spec § 7.3). */
final class PasswordResetMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $recipientName,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your CatApp password');
    }

    public function content(): Content
    {
        $name = e($this->recipientName);
        $link = e($this->link);

        return new Content(htmlString: <<<HTML
            <p>Hello {$name},</p>
            <p>Use this link to choose a new password for your CatApp account:</p>
            <p><a href="{$link}">{$link}</a></p>
            <p>The link expires in 60 minutes. If you did not ask for this, you can ignore this email; your password stays the same.</p>
            HTML);
    }
}
