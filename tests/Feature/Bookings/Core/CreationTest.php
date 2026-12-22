<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\CreateBookingFromAcceptedLine;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\ServiceRequestStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Proposals\Actions\ReleaseAcceptedLines;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Shared\Money\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// M3 spec § 3: bookings are created with the acceptance, in the same transaction.

it('creates one confirmation-pending booking per accepted line with the line figures', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['date' => eventsDate(40), 'location' => 'Kochi']);
    $event = $s['event'];
    expect($s['bookings'])->toHaveCount(2);

    $b = $s['bookings']['catering'];
    $line = AcceptedLine::query()->where('service_request_id', $b->service_request_id)->sole();
    expect($b->reference)->toMatch('/^BKG-\d{4}-\d{4}$/')
        ->and($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->partner_reconfirmed)->toBeFalse()
        ->and($b->agreed_amount)->toBe(10_584_000)
        ->and($b->partner_payable)->toBe(9_450_000)
        ->and($b->margin)->toBe(1_134_000)
        ->and($b->margin)->toBe($line->commission)
        ->and($b->package_name)->toBe('Classic sadya')
        ->and($b->scope)->toBe(['Service staff'])
        ->and($b->selected_optional_ids)->toBe([])
        ->and($b->dateString())->toBe(eventsDate(40))
        ->and($b->location)->toBe('Kochi')
        ->and($b->event_id)->toBe($event->id)
        ->and($b->customer_id)->toBe($event->customer_id)
        ->and($b->partner_id)->toBe($s['partners']['catering']->id)
        ->and($b->quotation_id)->toBe($s['quotations']['catering']->id)
        ->and($b->proposal_id)->toBe($s['proposal']->id)
        ->and($b->proposal_version)->toBe(1)
        ->and($b->proposal_line_id)->toBe('line-1')
        ->and($b->decision_id)->toBe($s['decision']->id)
        ->and($b->accepted_line_id)->toBe($line->id)
        ->and($b->assigned_executive_id)->toBe($s['executive']->id)
        ->and($b->version)->toBe(1)
        ->and($line->booking_id)->toBe($b->id);

    // History, audit, activity.
    $rev = $b->revisions()->sole();
    expect($rev->kind)->toBe(RevisionKind::Created)
        ->and($rev->summary)->toBe("Created from {$s['proposal']->reference} v1 (accepted)")
        ->and($rev->after)->toBe(['agreedAmount' => 10_584_000, 'partnerPayable' => 9_450_000])
        ->and($rev->by_kind)->toBe('customer')
        ->and($rev->by_id)->toBe($event->customer_id)
        ->and($rev->by_name)->toBe($s['customer']->name.' via Omar Operations');
    $audit = DB::table('audit_logs')->where('action', 'booking.created')->where('entity_id', $b->id)->sole();
    expect(json_decode((string) $audit->after, true))->toEqual([
        'proposal' => $s['proposal']->reference, 'version' => 1, 'quotation' => $s['quotations']['catering']->reference,
        'quotationVersion' => 1, 'agreedAmount' => 10_584_000, 'source' => 'proposal',
    ])->and($audit->entity_type)->toBe('bookings');
    $activity = ActivityEntry::query()->where('subject_type', 'booking')->where('subject_id', $b->id)->sole();
    expect($activity->title)->toBe("Booking {$b->reference} created — confirmation pending")
        ->and($activity->detail)->toBe($line->title.' · '.Money::formatInr(10_584_000))
        ->and($activity->internal)->toBeFalse()
        ->and(ActivityEntry::query()->where('title', 'Acceptance recorded — confirmation pending')->exists())->toBeFalse();

    // The confirm task is keyed by booking (the M2 line key is gone).
    $task = bookingsTask("confirm-booking:{$b->id}");
    expect($task)->not->toBeNull()
        ->and($task->title)->toBe("Reconfirm partner and confirm booking {$b->reference}")
        ->and($task->description)->toBe('Catering · '.$s['partners']['catering']->business_name)
        ->and($task->priority)->toBe('high')
        ->and($task->assignee_id)->toBe($s['executive']->id)
        ->and($task->related_type)->toBe('booking')
        ->and($task->related_id)->toBe($b->id)
        ->and(bookingsTask("confirm-booking:{$line->id}"))->toBeNull();

    // Event graph reads real bookings.
    $sr = ServiceRequest::query()->findOrFail($b->service_request_id);
    expect($sr->status_internal)->toBe(ServiceRequestStatus::AcceptedPendingConfirmation)
        ->and($event->status_internal)->toBe(EventStatus::BookingConfirmationPending);
});

it('fills bookingIds in the staff decision response', function () {
    $s = sourcingScenario(['catering', 'photography']);
    $ops = bookingsOps();

    $res = bookingsAdmin($ops, 'POST', "/proposals/{$s['proposal']->id}/decisions", [
        'kind' => 'accepted', 'channel' => 'recorded_by_staff', 'channelDetail' => 'phone', 'packageId' => 'pkg-1',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('data');

    $ids = Booking::query()->orderBy('reference')->pluck('id')->all();
    expect($ids)->toHaveCount(2)
        ->and($res['bookingIds'])->toBe($ids)
        ->and($res['acceptedLineIds'])->toBe(['line-1', 'line-2']);
});

it('adds selected extras to scope and amounts, and records an app acceptance as the customer', function () {
    $s = bookingsAccepted(['catering'], ['app' => true, 'optionalIds' => ['line-1:o1']]);
    $b = $s['bookings']['catering'];

    expect($b->scope)->toBe(['Service staff', 'Optional: Dessert bar'])
        ->and($b->selected_optional_ids)->toBe(['line-1:o1'])
        ->and($b->agreed_amount)->toBe(10_584_000 + 118_000)
        ->and($b->partner_payable)->toBe(9_450_000 + 118_000)
        ->and($b->margin)->toBe(1_134_000);
    $rev = $b->revisions()->sole();
    expect($rev->by_kind)->toBe('customer')->and($rev->by_name)->toBe('Asha Menon');
});

it('books only the accepted lines of a partial acceptance', function () {
    $s = bookingsAccepted(['catering', 'photography'], ['lineIds' => ['line-2']]);

    expect(array_keys($s['bookings']))->toBe(['photography'])
        ->and($s['bookings']['photography']->revisions()->sole()->summary)->toEndWith('v1 (partially accepted)')
        ->and(Booking::query()->count())->toBe(1);
});

it('is idempotent per line and refuses a second live booking for a service', function () {
    $s = bookingsAccepted();
    $b = $s['bookings']['catering'];
    $line = AcceptedLine::query()->findOrFail($b->accepted_line_id);

    expect(CreateBookingFromAcceptedLine::handle($line, BookingActor::system())->id)->toBe($b->id)
        ->and(Booking::query()->count())->toBe(1);

    // DB guard: one booking per service request unless cancelled.
    $other = $line->replicate(['id', 'booking_id']);
    $other->forceFill(['released_at' => now(), 'released_reason' => 'test'])->save();
    $copy = $b->replicate(['id', 'reference', 'accepted_line_id', 'version']);
    $copy->forceFill(['reference' => 'BKG-2099-0001', 'accepted_line_id' => $other->id]);
    expect(fn () => DB::transaction(fn () => $copy->save()))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses to book a released line and lets the service be booked again after a cancellation', function () {
    $s = bookingsAccepted();
    $b = bookingsAt($s['bookings']['catering'], BookingStatus::Cancelled);
    ReleaseAcceptedLines::forBooking($b->id);
    $line = AcceptedLine::query()->findOrFail($b->accepted_line_id);

    expect($line->released_at)->not->toBeNull()
        ->and($line->released_reason)->toBe(ReleaseAcceptedLines::BOOKING_CANCELLED);
    // A booked line returns its booking even when released.
    expect(CreateBookingFromAcceptedLine::handle($line, BookingActor::system())->id)->toBe($b->id);

    $fresh = $line->replicate(['id', 'booking_id', 'released_at', 'released_reason']);
    $fresh->save();
    $second = CreateBookingFromAcceptedLine::handle($fresh, BookingActor::system());
    expect($second->id)->not->toBe($b->id)
        ->and($second->status)->toBe(BookingStatus::ConfirmationPending)
        ->and(Booking::query()->where('service_request_id', $b->service_request_id)->count())->toBe(2);

    // An unbooked released line is a programming error.
    expect(fn () => CreateBookingFromAcceptedLine::handle(new AcceptedLine(['released_at' => now()]), BookingActor::system()))->toThrow(LogicException::class);
});
