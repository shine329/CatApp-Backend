<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

use Illuminate\Support\Carbon;

/**
 * One alert to a partner business (M3b § B1), sent on every configured
 * channel by `PartnerAlerts::send()`. Content rules: service name, event
 * reference, date, city only and the partner's own amount where relevant —
 * never the customer's name, phone, email or exact venue. `actionPath` is a
 * partner-workspace path (e.g. `/partner/bookings/{id}`).
 */
final readonly class PartnerAlert
{
    public const QUOTATION_REQUEST = 'quotation_request';

    public const QUOTATION_VISIBLE = 'quotation_visible';

    public const QUOTATION_NOT_SELECTED = 'quotation_not_selected';

    public const BOOKING_CONFIRM_REQUEST = 'booking_confirm_request';

    public const BOOKING_CHANGED = 'booking_changed';

    public const BOOKING_CONFIRMED = 'booking_confirmed';

    /** @param list<string> $lines */
    public function __construct(
        public string $partnerId,
        public string $type,
        public string $subject,
        public string $headline,
        public array $lines,
        public string $actionLabel,
        public string $actionPath,
        public string $dedupeKey,
    ) {}

    /**
     * The standard fact lines: service, event reference, date and city (never
     * the venue or the customer), plus the partner's own amount when given.
     *
     * @return list<string>
     */
    public static function facts(string $service, ?string $eventReference, ?string $date, ?string $city, ?string $amount = null): array
    {
        $lines = ["Service: {$service}"];
        if ($eventReference !== null && $eventReference !== '') {
            $lines[] = "Event: {$eventReference}";
        }
        $lines[] = 'Date: '.self::date($date);
        if ($city !== null && trim($city) !== '') {
            $lines[] = 'City: '.trim($city);
        }
        if ($amount !== null) {
            $lines[] = "Your amount: {$amount}";
        }

        return $lines;
    }

    /** `2027-01-21` → `21 Jan 2027`; null → "to be confirmed". */
    public static function date(?string $date): string
    {
        if ($date === null || $date === '') {
            return 'to be confirmed';
        }

        return Carbon::parse($date)->format('j M Y');
    }
}
