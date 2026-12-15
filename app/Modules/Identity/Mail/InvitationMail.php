<?php

declare(strict_types=1);

namespace App\Modules\Identity\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "You're invited to CatApp" with the accept link (M1 spec § 7.3). */
final class InvitationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $recipientName,
        public readonly string $link,
        public readonly bool $partner,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->partner ? 'Set up your CatApp partner account' : 'You are invited to the CatApp console');
    }

    public function content(): Content
    {
        $name = e($this->recipientName);
        $link = e($this->link);
        $what = $this->partner ? 'your CatApp partner workspace' : 'the CatApp console';

        return new Content(htmlString: <<<HTML
            <p>Hello {$name},</p>
            <p>You have been invited to {$what}. Choose a password to activate your account:</p>
            <p><a href="{$link}">{$link}</a></p>
            <p>The link expires in 72 hours. If you were not expecting this email, you can ignore it.</p>
            HTML);
    }
}
