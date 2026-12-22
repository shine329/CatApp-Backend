<?php

declare(strict_types=1);

use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Alerts\PartnerAlertChannel;
use App\Shared\Alerts\PartnerAlertMail;
use App\Shared\Alerts\PartnerAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * M3b § B: partner alerts by email (channel hook, recipients, dedupe,
 * content without customer data, triggers).
 */

beforeEach(function (): void {
    Mail::fake();
    config(['catapp.partner_portal_url' => 'https://partners.example.test']);
});

function partnerAlertsSample(string $partnerId, string $key = 'k1'): PartnerAlert
{
    return new PartnerAlert($partnerId, PartnerAlert::BOOKING_CHANGED, 'Booking BKG-1 was updated', 'There is an update.', ['Service: Catering'], 'View booking', '/partner/bookings/b1', $key);
}

/** Asserts a partner alert mail carries no customer contact or venue data. */
function partnerAlertsAssertNoCustomerData(PartnerAlertMail $mail, Customer $customer): void
{
    $html = $mail->render();
    expect($html)->not->toContain($customer->name)
        ->not->toContain($customer->phone_e164)
        ->not->toContain('Grand Hall Residency')
        ->not->toContain('Marine Drive');
    if ($customer->email !== null && $customer->email !== '') {
        expect($html)->not->toContain($customer->email);
    }
}

it('emails a quotation request with service, event, date and city only', function () {
    $s = quotationsDirectScene();
    $partner = sourcingPartner();
    $staff = User::query()->findOrFail($s['event']->assigned_executive_id);

    sourcingSend($staff, $s['sr'], [$partner->id])->assertOk();

    $date = PartnerAlert::date($s['event']->dateString());
    $mails = quotationsDirectMails("New quotation request: Catering on {$date}");
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->hasTo(sourcingPartnerUser($partner)->email))->toBeTrue();
    $html = $mails[0]->render();
    expect($html)->toContain($s['event']->reference)->toContain('City: Kochi')
        ->toContain('https://partners.example.test/partner/requests/');
    partnerAlertsAssertNoCustomerData($mails[0], $s['customer']);
    expect(DB::table('partner_alert_log')->where('partner_id', $partner->id)->where('type', 'quotation_request')->value('status'))->toBe('sent');
});

it('emails a request the customer sent from the app', function () {
    $s = quotationsDirectScene();
    $partner = sourcingPartner();

    eventsApp($s['token'], 'POST', "/service-requests/{$s['sr']->id}/invitations", ['partnerIds' => [$partner->id]], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

    expect(Mail::sent(PartnerAlertMail::class, fn (PartnerAlertMail $m): bool => $m->alert->type === PartnerAlert::QUOTATION_REQUEST && $m->hasTo(sourcingPartnerUser($partner)->email)))->toHaveCount(1);
});

it('falls back to the business email and skips partners with nobody to email', function () {
    $partner = sourcingPartner('catering', 'Kochi', ['email' => 'office@partner.example.test']);
    User::query()->where('partner_id', $partner->id)->update(['status' => UserStatus::Suspended->value]);

    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    Mail::assertSent(PartnerAlertMail::class, fn (PartnerAlertMail $m): bool => $m->hasTo('office@partner.example.test') && count($m->to) === 1);

    $empty = sourcingPartner('catering', 'Kochi', ['email' => '']);
    User::query()->where('partner_id', $empty->id)->update(['status' => UserStatus::Suspended->value]);
    PartnerAlerts::deliver(partnerAlertsSample($empty->id));
    expect(DB::table('partner_alert_log')->where('partner_id', $empty->id)->value('status'))->toBe('skipped');
});

it('emails each active partner user separately and never twice for the same key', function () {
    $partner = sourcingPartner();
    $second = partnersUserFor($partner);

    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    PartnerAlerts::deliver(partnerAlertsSample($partner->id));

    $mails = Mail::sent(PartnerAlertMail::class)->values();
    expect($mails)->toHaveCount(2)
        ->and($mails->filter(fn (PartnerAlertMail $m): bool => count($m->to) === 1))->toHaveCount(2)
        ->and($mails->filter(fn (PartnerAlertMail $m): bool => $m->hasTo($second->email)))->toHaveCount(1)
        ->and(DB::table('partner_alert_log')->where('partner_id', $partner->id)->sole()->recipients)->toBe(2);

    PartnerAlerts::deliver(partnerAlertsSample($partner->id, 'k2'));
    expect(Mail::sent(PartnerAlertMail::class))->toHaveCount(4);
});

it('follows the channel configuration', function () {
    $partner = sourcingPartner();

    config(['catapp.partner_alerts.channels' => []]);
    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    Mail::assertNothingSent();

    config(['catapp.partner_alerts.channels' => ['whatsapp']]);
    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    Mail::assertNothingSent();
    expect(DB::table('partner_alert_log')->count())->toBe(0);

    config(['catapp.partner_alerts.channels' => ['email']]);
    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    Mail::assertSentCount(1);
});

it('logs a failed channel without the address and retries it later', function () {
    $partner = sourcingPartner();
    config([
        'catapp.partner_alerts.drivers' => ['boom' => PartnerAlertsThrowingChannel::class],
        'catapp.partner_alerts.channels' => ['boom'],
    ]);
    Log::spy();

    PartnerAlerts::deliver(partnerAlertsSample($partner->id));

    $email = sourcingPartnerUser($partner)->email;
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'Partner alert boom failed'
        && $context['partner_id'] === $partner->id
        && ! str_contains(json_encode($context) ?: '', $email))->once();
    $row = DB::table('partner_alert_log')->sole();
    expect($row->status)->toBe('failed')->and($row->error)->not->toContain($email);

    PartnerAlertsThrowingChannel::$fail = false;
    PartnerAlerts::deliver(partnerAlertsSample($partner->id));
    expect(DB::table('partner_alert_log')->sole()->status)->toBe('sent');
    PartnerAlertsThrowingChannel::$fail = true;
});

it('sends nothing when the write rolls back', function () {
    $partner = sourcingPartner();

    try {
        DB::transaction(function () use ($partner): void {
            PartnerAlerts::send(partnerAlertsSample($partner->id));
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    app()->terminate();

    Mail::assertNothingSent();
});

it('emails booking confirmation requests, confirmations and changes', function () {
    $s = bookingsAccepted(['catering'], ['app' => true]);
    $b = $s['bookings']['catering'];
    $partner = $s['partners']['catering'];
    $ops = $s['ops'];
    $email = sourcingPartnerUser($partner)->email;

    // Proposal path: the booking's creation asks the partner (delivered after the next response).
    bookingsAdmin($ops, 'GET', "/bookings/{$b->id}")->assertOk();
    $created = quotationsDirectMails("Please confirm booking {$b->reference}");
    expect($created)->toHaveCount(1)->and($created[0]->hasTo($email))->toBeTrue();
    expect($created[0]->render())->toContain('Your amount: ')->toContain('/partner/bookings/'.$b->id);
    partnerAlertsAssertNoCustomerData($created[0], $s['customer']);

    // Staff ask: one more email; the same ask retried on the unchanged booking is not re-sent.
    bookingsAdmin($ops, 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))->assertNoContent();
    bookingsAdmin($ops, 'POST', "/bookings/{$b->id}/request-partner-confirmation", [], bookingsVersion($b))->assertNoContent();
    expect(quotationsDirectMails("Please confirm booking {$b->reference}"))->toHaveCount(2);

    bookingsAt($b, BookingStatus::ConfirmationPending);
    $b->forceFill(['partner_reconfirmed' => true])->save();
    bookingsAdmin($ops, 'POST', "/bookings/{$b->id}/confirm", [], bookingsVersion($b))->assertNoContent();
    expect(quotationsDirectMails("Booking {$b->reference} is confirmed"))->toHaveCount(1);

    bookingsAdmin($ops, 'POST', "/bookings/{$b->id}/scope", ['scope' => ['Service staff', 'Extra counter'], 'amountDelta' => 0, 'reason' => 'Customer asked'], bookingsVersion($b))->assertNoContent();
    $changed = quotationsDirectMails("Booking {$b->reference} was updated");
    expect($changed)->toHaveCount(1)->and($changed[0]->render())->toContain('CatApp changed what this booking includes.');
});

it('tells the old partner when a booking is reassigned, without the amount', function () {
    $s = bookingsAccepted(['catering']);
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Confirmed);
    $old = $s['partners']['catering'];
    $new = sourcingPartner();

    bookingsAdmin($s['ops'], 'POST', "/bookings/{$b->id}/replace-partner", ['partnerId' => $new->id, 'partnerPayable' => 9_000_000, 'reason' => 'Unavailable'], bookingsVersion($b))->assertNoContent();

    $updated = Mail::sent(PartnerAlertMail::class, fn (PartnerAlertMail $m): bool => $m->alert->type === PartnerAlert::BOOKING_CHANGED)->values();
    expect($updated)->toHaveCount(1)
        ->and($updated[0]->hasTo(sourcingPartnerUser($old)->email))->toBeTrue()
        ->and($updated[0]->render())->not->toContain('Your amount');
    expect(Mail::sent(PartnerAlertMail::class, fn (PartnerAlertMail $m): bool => $m->alert->type === PartnerAlert::BOOKING_CONFIRM_REQUEST && $m->hasTo(sourcingPartnerUser($new)->email)))->toHaveCount(1);
});

it('emails nothing for an idempotent proposal decision replay', function () {
    $s = sourcingScenario(['catering'], true, ['customer' => ($app = sourcingAppCustomer())['customer']]);
    $key = (string) Str::uuid();

    eventsApp($app['token'], 'POST', "/proposals/{$s['proposal']->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1'], ['Idempotency-Key' => $key])->assertOk();
    eventsApp($app['token'], 'POST', "/proposals/{$s['proposal']->id}/decision", ['kind' => 'accept', 'packageId' => 'pkg-1'], ['Idempotency-Key' => $key])->assertOk();

    expect(quotationsDirectMails('Please confirm booking '.Booking::query()->sole()->reference))->toHaveCount(1);
});

final class PartnerAlertsThrowingChannel implements PartnerAlertChannel
{
    public static bool $fail = true;

    public function name(): string
    {
        return 'boom';
    }

    public function send(PartnerAlert $alert, array $recipients): int
    {
        if (self::$fail) {
            throw new RuntimeException('Could not deliver to '.($recipients[0]->email ?? 'someone@example.test'));
        }

        return count($recipients);
    }
}
