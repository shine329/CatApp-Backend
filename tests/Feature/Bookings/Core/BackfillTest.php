<?php

declare(strict_types=1);

use App\Modules\Bookings\Actions\BackfillBookings;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Events\Domain\EventStatus;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Models\Task;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Proposals\Models\AcceptedLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// M3 spec § 3 "Backfill migration": M2 accepted lines become bookings; idempotent.

/** M2 state: lines written by the model factory plus the M2 confirm task per line. */
function bookingsM2Acceptance(array $services = ['catering']): array
{
    $s = sourcingScenario($services);
    $decision = proposalsAccepted($s['proposal']);
    $lines = AcceptedLine::query()->where('decision_id', $decision->id)->orderBy('line_id')->get();
    foreach ($lines as $line) {
        app(AutoTasks::class)->open("confirm-booking:{$line->id}", 'Reconfirm partner and confirm booking: Catering', null, $line->event_id,
            ['type' => 'accepted_line', 'id' => $line->id, 'label' => 'x'], $s['executive']->id, Priority::High, 24);
    }

    return [...$s, 'decision' => $decision, 'lines' => $lines];
}

function bookingsRunBackfillMigration(): void
{
    $migration = require base_path('app/Modules/Bookings/Database/Migrations/2026_12_20_100090_backfill_bookings_from_accepted_lines.php');
    $migration->up();
}

it('turns unbooked live lines into bookings dated like the line and re-keys their tasks', function () {
    $m2 = bookingsM2Acceptance(['catering', 'photography']);
    [$first, $second] = [$m2['lines'][0], $m2['lines'][1]];
    $createdAt = Carbon::parse('2026-12-18 10:00:00');
    $first->forceFill(['created_at' => $createdAt])->saveQuietly();
    $oldTask = Task::query()->where('auto_key', "confirm-booking:{$first->id}")->sole();
    // Without real bookings the M2 lines no longer count for the event status.
    expect(sourcingRefresh($m2['event'])->status_internal)->not->toBe(EventStatus::BookingConfirmationPending);

    bookingsRunBackfillMigration();

    expect(Booking::query()->count())->toBe(2);
    $b = Booking::query()->where('accepted_line_id', $first->id)->sole();
    expect($first->refresh()->booking_id)->toBe($b->id)
        ->and($b->status)->toBe(BookingStatus::ConfirmationPending)
        ->and($b->created_at?->equalTo($createdAt))->toBeTrue()
        ->and($b->reference)->toStartWith('BKG-2026-')
        ->and($b->agreed_amount)->toBe($first->agreed_amount)
        ->and($b->margin)->toBe($first->commission)
        ->and($b->revisions()->sole()->by_name)->toBe($m2['decision']->actor_name)
        ->and($b->revisions()->sole()->created_at->equalTo($createdAt))->toBeTrue();

    // Same task row, new key and title, now about the booking.
    $task = $oldTask->refresh();
    expect($task->auto_key)->toBe("confirm-booking:{$b->id}")
        ->and($task->title)->toBe("Reconfirm partner and confirm booking {$b->reference}")
        ->and($task->related_type)->toBe('booking')
        ->and($task->related_id)->toBe($b->id)
        ->and(Task::query()->where('auto_key', 'like', 'confirm-booking:%')->count())->toBe(2)
        ->and(Booking::query()->where('accepted_line_id', $second->id)->exists())->toBeTrue()
        ->and($m2['event']->refresh()->status_internal)->toBe(EventStatus::BookingConfirmationPending);
});

it('skips released lines and lines that already have a booking, and is idempotent', function () {
    $m2 = bookingsM2Acceptance(['catering', 'photography']);
    $m2['lines'][1]->forceFill(['released_at' => Carbon::now(), 'released_reason' => 'Service cancelled'])->save();

    expect(app(BackfillBookings::class)->run())->toBe(1);
    $count = Booking::query()->count();
    $revisions = DB::table('booking_revisions')->count();

    bookingsRunBackfillMigration();
    expect(app(BackfillBookings::class)->run())->toBe(0)
        ->and(Booking::query()->count())->toBe($count)
        ->and($count)->toBe(1)
        ->and(DB::table('booking_revisions')->count())->toBe($revisions)
        ->and(Booking::query()->where('accepted_line_id', $m2['lines'][1]->id)->exists())->toBeFalse();
});

it('opens a booking task when the M2 task is gone', function () {
    $m2 = bookingsM2Acceptance();
    Task::query()->where('auto_key', "confirm-booking:{$m2['lines'][0]->id}")->update(['status' => 'done']);

    bookingsRunBackfillMigration();

    $b = Booking::query()->sole();
    expect(bookingsTask("confirm-booking:{$b->id}"))->not->toBeNull()
        ->and(Task::query()->where('auto_key', "confirm-booking:{$m2['lines'][0]->id}")->value('status')->value)->toBe('done');
});
