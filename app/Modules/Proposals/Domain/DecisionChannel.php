<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Domain;

/** `customer_decisions.channel`: only the app records `mobile_app` (spec § 4.6). */
enum DecisionChannel: string
{
    case MobileApp = 'mobile_app';
    case RecordedByStaff = 'recorded_by_staff';

    /** Allowed `channel_detail` values. */
    public const DETAILS = ['phone', 'whatsapp', 'email', 'in_person', 'customer_app'];
}
