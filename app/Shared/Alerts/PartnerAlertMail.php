<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The email form of a `PartnerAlert`: headline, fact lines and a link into the partner workspace. */
final class PartnerAlertMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly PartnerAlert $alert,
        public readonly string $recipientName,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->alert->subject);
    }

    public function content(): Content
    {
        $name = e($this->recipientName !== '' ? $this->recipientName : 'there');
        $headline = e($this->alert->headline);
        $items = implode('', array_map(fn (string $line): string => '<li>'.e($line).'</li>', $this->alert->lines));
        $list = $items !== '' ? "<ul>{$items}</ul>" : '';
        $link = e($this->link);
        $label = e($this->alert->actionLabel);

        return new Content(htmlString: <<<HTML
            <p>Hello {$name},</p>
            <p>{$headline}</p>
            {$list}
            <p><a href="{$link}">{$label}</a></p>
            <p>Sign in to your CatApp partner workspace for the details. Please do not reply to this email.</p>
            HTML);
    }
}
