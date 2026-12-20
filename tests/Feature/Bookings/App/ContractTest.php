<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use Illuminate\Support\Str;

// M3 spec § 5 / BD § 15 #3: the app never receives internal money figures or partner contact details.

const BOOKINGS_C_FORBIDDEN = [
    'margin', 'partnerPayable', 'commission', 'quotationId', 'quotationVersion', 'contactPhone', 'phone', 'phoneE164', 'email', 'contactName',
    'partnerReconfirmed', 'partnerAvailabilityReconfirmed', 'acceptedLineId', 'decisionId', 'assignedExecutiveId',
    'executive', 'revisions', 'cancellationReason', 'disputeReason', 'statusBeforeCancellation', 'completionNote',
    'recordedById', 'customerId', 'partnerConfirmedAt', 'confirmedById',
];

/** @return list<string> every key at any depth */
function bookingsCKeys(mixed $data): array
{
    if (! is_array($data)) {
        return [];
    }
    $keys = [];
    foreach ($data as $k => $v) {
        if (is_string($k)) {
            $keys[] = $k;
        }
        array_push($keys, ...bookingsCKeys($v));
    }

    return $keys;
}

it('never sends margin, partner payable or the partner phone to the app', function () {
    $app = sourcingAppCustomer();
    $sc = sourcingScenario(['catering', 'photography'], true, ['customer' => $app['customer']]);
    $token = $app['token'];
    $event = $sc['event'];

    $bodies = [];
    $bodies[] = eventsApp($token, 'POST', "/proposals/{$sc['proposal']->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $bookings = eventsApp($token, 'GET', "/events/{$event->id}/bookings")->assertOk();
    $bodies[] = $bookings;
    [$first, $second] = array_column($bookings->json('data'), 'id');
    $b1 = Booking::query()->findOrFail($first);
    $b2 = Booking::query()->findOrFail($second);
    bookingsAt($b1, BookingStatus::Completed);
    bookingsAt($b2, BookingStatus::Confirmed);

    $bodies[] = eventsApp($token, 'GET', "/bookings/{$first}")->assertOk();
    $bodies[] = eventsApp($token, 'POST', "/bookings/{$second}/change-requests", ['type' => 'modification', 'message' => 'Please arrive earlier'])->assertOk();
    $bodies[] = eventsApp($token, 'PUT', "/bookings/{$first}/review", ['rating' => 5, 'text' => 'Great', 'careRating' => 4])->assertOk();
    $bodies[] = eventsApp($token, 'GET', "/bookings/{$first}/review")->assertOk();
    $bodies[] = eventsApp($token, 'GET', '/events')->assertOk();
    $bodies[] = eventsApp($token, 'GET', "/events/{$event->id}")->assertOk();
    $bodies[] = eventsApp($token, 'GET', "/events/{$event->id}/service-requests")->assertOk();

    $phones = array_values(array_filter(array_map(fn ($p) => $p->phone, $sc['partners'])));
    expect($phones)->not->toBe([]);
    foreach ($bodies as $res) {
        $json = $res->json();
        $raw = (string) $res->getContent();
        expect(array_values(array_intersect(bookingsCKeys($json), BOOKINGS_C_FORBIDDEN)))->toBe([]);
        foreach ($phones as $phone) {
            $digits = substr(preg_replace('/\D/', '', $phone) ?? '', -10);
            expect(str_contains($raw, $phone))->toBeFalse()
                ->and(str_contains(preg_replace('/\D/', '', $raw) ?? '', $digits))->toBeFalse();
        }
        // No payment data in any booking (U1/U4).
        foreach (bookingsCKeys($json) as $k) {
            expect($k)->not->toBeIn(['advanceRequired', 'amountPaid', 'outstanding', 'settlement', 'refunds', 'proof']);
        }
    }
    foreach ($bookings->json('data') as $b) {
        expect($b['payments'])->toBe([]);
    }
});
