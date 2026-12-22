<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

/** A person or mailbox of the partner business that receives alerts; each channel uses what it needs. */
final readonly class PartnerAlertRecipient
{
    public function __construct(
        public string $name,
        public ?string $email,
        public ?string $phone,
    ) {}
}
