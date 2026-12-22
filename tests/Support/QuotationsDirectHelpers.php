<?php

declare(strict_types=1);

use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Alerts\PartnerAlertMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * M3b direct quotations test helpers, prefixed `quotationsDirect`.
 *
 * Golden figures (`quotationsDirectScene()`):
 *   `cheap`: 200 × ₹400 + 5 % = 8,400,000 payable, 12 % → customer 9,408,000;
 *   `dear`:  200 × ₹450 + 5 % = 9,450,000 payable, 12 % → customer 10,584,000;
 *   extra `o1` on both: ₹1,000 + 18 % = 118,000.
 */

/**
 * An app customer's verified catering event (venue "Grand Hall Residency",
 * city Kochi) with two approved, customer-visible quotations from two partners.
 *
 * @return array{token: string, customer: Customer, event: Event, sr: ServiceRequest, cheap: Quotation, dear: Quotation, cheapPartner: ServicePartner, dearPartner: ServicePartner}
 */
function quotationsDirectScene(): array
{
    $app = sourcingAppCustomer();
    $event = sourcingVerifiedEvent(['catering'], ['customer' => $app['customer']]);
    $event->forceFill(['venue_name' => 'Grand Hall Residency', 'venue_address' => '12 Marine Drive'])->save();
    $sr = sourcingServiceRequest($event);
    $dearPartner = sourcingPartner('catering', 'Kochi', ['business_name' => 'Dear Caterers']);
    $cheapPartner = sourcingPartner('catering', 'Kochi', ['business_name' => 'Cheap Caterers']);
    $dear = quotationsApproved(sourcingInvitation($sr, $dearPartner));
    $cheapContent = quotationsContent(['items' => [
        ['id' => 'i1', 'name' => 'Veg buffet', 'description' => '', 'method' => 'per_plate', 'quantity' => 200, 'unit' => 'plate', 'unitPrice' => 40_000, 'discountBp' => 0, 'taxBp' => 500],
    ], 'terms' => "- Payment to CatApp\n- No outside food", 'cancellationTerms' => 'Free until 7 days before.', 'notesToCatApp' => 'INTERNAL partner note']);
    $cheap = quotationsApproved(quotationsSubmitted(sourcingInvitation($sr, $cheapPartner), $cheapContent));
    $cheap->forceFill(['negotiation_notes' => 'INTERNAL negotiation'])->save();

    return [
        'token' => $app['token'],
        'customer' => $app['customer'],
        'event' => sourcingRefresh($event),
        'sr' => $sr,
        'cheap' => $cheap->refresh(),
        'dear' => $dear->refresh(),
        'cheapPartner' => $cheapPartner,
        'dearPartner' => $dearPartner,
    ];
}

/** `POST /app/quotations/{id}/accept` with a fresh (or given) Idempotency-Key. */
function quotationsDirectAccept(string $token, Quotation $q, array $body = [], ?string $key = null): TestResponse
{
    return eventsApp($token, 'POST', "/quotations/{$q->id}/accept", $body + ['version' => $q->approved_version], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** Every key anywhere in a JSON-decoded value (recursively). @return list<string> */
function quotationsDirectKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }
    $keys = [];
    foreach ($value as $k => $v) {
        if (is_string($k)) {
            $keys[] = $k;
        }
        array_push($keys, ...quotationsDirectKeys($v));
    }

    return $keys;
}

/** Partner alert mails sent with this subject (Mail::fake). @return list<PartnerAlertMail> */
function quotationsDirectMails(string $subject): array
{
    return Mail::sent(PartnerAlertMail::class, fn (PartnerAlertMail $m): bool => $m->alert->subject === $subject)->values()->all();
}
