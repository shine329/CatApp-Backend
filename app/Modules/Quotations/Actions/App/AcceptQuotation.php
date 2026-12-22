<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Actions\Admin\BookingLifecycle;
use App\Modules\Bookings\Actions\CreateBookingFromAcceptedLine;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Customers\Models\Customer;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Support\ProposalEffects;
use App\Modules\Quotations\Actions\SupersedeCompetingQuotations;
use App\Modules\Quotations\Domain\PricingStatus;
use App\Modules\Quotations\Models\PricingDecision;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\CustomerVisibility;
use App\Shared\Money\Money;
use App\Shared\Money\QuotationCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /app/quotations/{id}/accept` `{version, optionalIds?}` (M3b § A3):
 * the event owner accepts a customer-visible quotation directly; one
 * transaction, `Idempotency-Key` required (route).
 *
 *   1. lock the service request (then the quotation);
 *   2. re-check customer visibility (`CustomerVisibility`) → 409:
 *      expired "This quotation has expired."; hidden / not approved / pricing
 *      pending / event closed "This quotation is no longer available.";
 *      "This service already has a booking."; "The service was cancelled.";
 *      a quotation the customer never saw → 404;
 *   3. `version` ≠ the approved version → 409 "The partner updated this
 *      quotation. Please review it again." (`errors.version`);
 *   4. unknown `optionalIds` → 422.
 *
 * Records an `accepted_lines` row (`source = quotation`, no proposal or
 * decision, pinned pricing decision): agreed = customer price + extras
 * (price + tax, passed through at 100 %), payable = partner payable +
 * extras, commission = the difference, advance 0. Supersedes the competing
 * quotations (their partners are told, without the winner), creates the
 * booking and asks the partner to confirm at once (in-app + email),
 * customer-visible activity "Quotation {ref} accepted", audit
 * `quotation.accepted_by_customer`, executive notification "Customer accepted
 * a quotation — confirm booking {ref}", event status recompute.
 */
final class AcceptQuotation
{
    public const EXPIRED = 'This quotation has expired.';

    public const UNAVAILABLE = 'This quotation is no longer available.';

    public const BOOKED = 'This service already has a booking.';

    public const SERVICE_CANCELLED = 'The service was cancelled.';

    public const VERSION_CHANGED = 'The partner updated this quotation. Please review it again.';

    public const BAD_EXTRA = 'An optional extra does not belong to this quotation.';

    public function __construct(private readonly EventStatusRefresher $status) {}

    public function __invoke(CustomerAccount $account, Customer $customer, string $id, mixed $version, mixed $optionalIds): Booking
    {
        if (! is_int($version) || $version < 1) {
            throw Errors::app(['version' => 'Send the quotation version you reviewed.']);
        }
        $optional = self::ids($optionalIds);

        try {
            return DB::transaction(fn (): Booking => $this->accept($account, $customer, $id, $version, $optional));
        } catch (UniqueConstraintViolationException) {
            // A concurrent acceptance of the same service won the race.
            throw Errors::conflict(self::BOOKED);
        }
    }

    /** @param list<string> $optional */
    private function accept(CustomerAccount $account, Customer $customer, string $id, int $version, array $optional): Booking
    {
        $peek = Quotation::query()->find($id);
        $event = $peek !== null ? Event::query()->whereKey($peek->event_id)->where('customer_id', $customer->id)->first() : null;
        if ($peek === null || $event === null || $event->is_draft) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }
        /** @var ServiceRequest $sr */
        $sr = ServiceRequest::query()->whereKey($peek->service_request_id)->lockForUpdate()->firstOrFail();
        /** @var Quotation $q */
        $q = Quotation::query()->whereKey($peek->id)->lockForUpdate()->firstOrFail();

        $reason = CustomerVisibility::reason($q);
        if ($reason !== CustomerVisibility::VISIBLE) {
            if ($q->customer_first_shown_at === null) {
                throw new HttpException(404, Quotation::NOT_FOUND);
            }
            throw Errors::conflict(match ($reason) {
                CustomerVisibility::EXPIRED => self::EXPIRED,
                CustomerVisibility::SERVICE_BOOKED => self::BOOKED,
                CustomerVisibility::SERVICE_CANCELLED => self::SERVICE_CANCELLED,
                default => self::UNAVAILABLE,
            });
        }
        if ($version !== $q->approved_version) {
            throw Errors::conflict(self::VERSION_CHANGED, ['version' => [self::VERSION_CHANGED]]);
        }

        /** @var PricingDecision $pricing */
        $pricing = PricingDecision::query()->where('quotation_id', $q->id)->where('status', PricingStatus::Active->value)->lockForUpdate()->firstOrFail();
        $content = $q->versionRow($version)->content ?? [];
        $known = [];
        foreach ((array) ($content['optional'] ?? []) as $o) {
            if (is_array($o) && is_string($o['id'] ?? null)) {
                $known[$o['id']] = true;
            }
        }
        $bad = array_values(array_filter($optional, fn (string $oid): bool => ! isset($known[$oid])));
        if ($bad !== []) {
            throw Errors::make(422, self::BAD_EXTRA, ['optionalIds' => $bad]);
        }

        $b = QuotationCalculator::calculate($content, $optional);
        $extras = $b['extrasAmount'] + $b['extrasTax'];
        $agreed = $pricing->customer_price + $extras;
        $payable = $pricing->partner_payable + $extras;
        $service = CatalogNames::service($q->service_category_id);
        $name = $customer->name !== '' ? $customer->name : 'Customer';

        $line = new AcceptedLine;
        $line->forceFill([
            'source' => AcceptedLine::SOURCE_QUOTATION,
            'decision_id' => null,
            'proposal_id' => null,
            'proposal_version' => null,
            'package_id' => null,
            'line_id' => null,
            'pricing_decision_id' => $pricing->id,
            'event_id' => $event->id,
            'service_request_id' => $sr->id,
            'service_category_id' => $q->service_category_id,
            'partner_id' => $q->partner_id,
            'quotation_id' => $q->id,
            'quotation_version' => $version,
            'title' => mb_substr($service, 0, 255),
            'line_payable' => $pricing->customer_price,
            'optional_ids' => $optional,
            'extras_amount' => $extras,
            'agreed_amount' => $agreed,
            'partner_payable' => $payable,
            'commission' => $agreed - $payable,
            'advance_amount' => 0,
        ])->save();

        SupersedeCompetingQuotations::handle($sr->id, $q->id);

        $actor = BookingActor::customer($customer, $name);
        $booking = CreateBookingFromAcceptedLine::handle($line, $actor);
        // The partner is asked to confirm at once (in-app notification + email).
        BookingLifecycle::requestPartnerConfirmation($booking, $actor);

        ProposalEffects::activity($event->id, 'quotation', $q->id, "Quotation {$q->reference} accepted", "{$service} · ".Money::formatInr($agreed), 'customer', $customer->id, $name, internal: false);
        Audit::record('quotation.accepted_by_customer', $q, after: [
            'version' => $version,
            'optionalIds' => $optional,
            'agreedAmount' => $agreed,
            'booking' => $booking->reference,
        ], actor: $account, entityLabel: $q->reference);
        BookingEffects::notifyExecutive(
            $booking,
            "Customer accepted a quotation — confirm booking {$booking->reference}",
            "{$q->reference} · {$service} · ".Money::formatInr($agreed),
            "quotation-accepted:{$q->id}:{$booking->id}",
            null,
            type: ProposalEffects::CUSTOMER_ACCEPTED,
            managersIfNone: true,
            payload: ['quotationId' => $q->id],
        );

        $this->status->refresh($event);

        return $booking->refresh();
    }

    /** @return list<string> distinct ids, input order */
    private static function ids(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > 30) {
            throw Errors::app(['optionalIds' => 'Send the optional extras as a list of ids.']);
        }
        $out = [];
        foreach ($value as $v) {
            if (! is_string($v) || $v === '' || mb_strlen($v) > 64) {
                throw Errors::app(['optionalIds' => 'Send the optional extras as a list of ids.']);
            }
            $out[$v] = true;
        }

        return array_keys($out);
    }
}
