<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Support;

use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Models\BookingRevision;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Support\AutoTasks;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Outbox;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Proposals\Support\ProposalEffects;
use App\Shared\Alerts\PartnerAlert;
use App\Shared\Alerts\PartnerAlerts;
use App\Shared\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Booking side effects (M3 spec § 4, § 6), thin wrappers over the Events and
 * Proposals helpers so every package writes them the same way. All run in
 * the caller's transaction.
 *
 *   - `revision()`        booking history row (append-only);
 *   - `activity()`        event activity entry, subject `booking`; internal unless `customerVisible`;
 *   - `notifyPartnerUsers()` / `notifyExecutive()` / `notifyHolders()`  staff & partner in-app notifications (outbox);
 *   - `customerOutbox()`  customer notification intent (delivery M4);
 *   - `openTask()` / `completeTask()`  automatic tasks keyed `{step}:{bookingId}`.
 */
final class BookingEffects
{
    // Staff / partner notification types (console `NotificationType`).
    public const BOOKING_CONFIRMED = 'booking_confirmed';

    public const PARTNER_RESPONSE = 'partner_response';

    // Customer notification types (spec § 6; delivery in M4).
    public const CUSTOMER_BOOKING_CONFIRMED = 'bookingConfirmed';

    public const CUSTOMER_BOOKING_CHANGED = 'bookingChanged';

    public const CUSTOMER_SERVICE_COMPLETED = 'serviceCompleted';

    public const CUSTOMER_REVIEW_REQUEST = 'reviewRequest';

    /** Default customer texts per type (final copy is M4's). */
    private const CUSTOMER_TEXTS = [
        self::CUSTOMER_BOOKING_CONFIRMED => ['Booking {ref} confirmed', '{service} is confirmed.'],
        self::CUSTOMER_BOOKING_CHANGED => ['Booking {ref} updated', 'There is an update to your {service} booking.'],
        self::CUSTOMER_SERVICE_COMPLETED => ['{service} completed', 'Your {service} booking {ref} is complete.'],
        self::CUSTOMER_REVIEW_REQUEST => ['How was {service}?', 'Rate your experience with booking {ref}.'],
    ];

    /**
     * Appends a revision (console `revise`). Does not save the booking.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function revision(Booking $booking, RevisionKind $kind, string $summary, ?array $before, ?array $after, BookingActor $by, ?string $reason = null, ?Carbon $at = null): BookingRevision
    {
        $revision = new BookingRevision;
        $revision->forceFill([
            'booking_id' => $booking->id,
            'kind' => $kind,
            'summary' => mb_substr($summary, 0, 255),
            'before' => $before,
            'after' => $after,
            'by_kind' => $by->kind,
            'by_id' => $by->id,
            'by_name' => mb_substr($by->name, 0, 160),
            'reason' => $reason !== null && trim($reason) !== '' ? $reason : null,
            'created_at' => $at ?? Carbon::now(),
        ])->save();

        return $revision;
    }

    /** Event activity about the booking (mock `activity(..., 'booking', id, ...)`); customer-visible when asked. */
    public static function activity(Booking $booking, string $title, ?string $detail, BookingActor $by, bool $customerVisible = false): void
    {
        ProposalEffects::activity($booking->event_id, 'booking', $booking->id, $title, $detail, $by->kind, $by->id, $by->name, internal: ! $customerVisible);
    }

    /**
     * Notifies the booking partner's active users (link `/partner/bookings/{id}` by default).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function notifyPartnerUsers(Booking $booking, string $title, string $body, string $dedupeKey, ?User $actor, string $type = self::BOOKING_CONFIRMED, ?string $link = null, ?string $partnerId = null, array $payload = [], ?string $alert = null, ?string $alertKey = null, ?string $alertNote = null): void
    {
        if ($alert !== null) {
            self::alertPartner($booking, $alert, $alertKey ?? $dedupeKey, $partnerId, $alertNote);
        }
        /** @var list<string> $ids */
        $ids = User::query()
            ->where('partner_id', $partnerId ?? $booking->partner_id)
            ->where('status', UserStatus::Active->value)
            ->orderBy('id')
            ->pluck('id')
            ->all();
        Outbox::toUsers($type, $ids, $title, $body, $link ?? "/partner/bookings/{$booking->id}", $dedupeKey, $actor, $payload + self::payload($booking));
    }

    /**
     * Partner alert (email, M3b § B2) about the booking: `booking_confirm_request`,
     * `booking_changed` or `booking_confirmed`, to `$partnerId` (default the
     * booking's partner). Service, event reference, date, city (never the
     * venue or the customer) and — for the booking's current partner — their
     * own amount. Sent after commit and after the response; deduped by `$dedupeKey`.
     */
    public static function alertPartner(Booking $booking, string $type, string $dedupeKey, ?string $partnerId = null, ?string $note = null): void
    {
        $current = $partnerId === null || $partnerId === $booking->partner_id;
        /** @var object{reference: string|null, location: string|null}|null $event */
        $event = DB::table('events')->where('id', $booking->event_id)->first(['reference', 'location']);
        $lines = PartnerAlert::facts(
            CatalogNames::service($booking->service_category_id),
            $event?->reference,
            $booking->dateString(),
            $event?->location,
            $current ? Money::formatInr($booking->partner_payable) : null,
        );
        $ref = $booking->reference;
        [$subject, $headline, $label] = match ($type) {
            PartnerAlert::BOOKING_CONFIRM_REQUEST => ["Please confirm booking {$ref}", 'A customer has booked you through CatApp. Please confirm your availability in the partner workspace.', 'Confirm availability'],
            PartnerAlert::BOOKING_CONFIRMED => ["Booking {$ref} is confirmed", 'CatApp has confirmed this booking with the customer.', 'View booking'],
            default => ["Booking {$ref} was updated", 'There is an update to this booking.', 'View booking'],
        };
        if ($note !== null && $note !== '') {
            $headline = $note;
        }

        PartnerAlerts::send(new PartnerAlert(
            partnerId: $partnerId ?? $booking->partner_id,
            type: $type,
            subject: $subject,
            headline: $headline,
            lines: $lines,
            actionLabel: $label,
            actionPath: $current ? "/partner/bookings/{$booking->id}" : '/partner/bookings',
            dedupeKey: "{$type}:{$dedupeKey}",
        ));
    }

    /**
     * Notifies the booking's executive; with `$managersIfNone`, all
     * `bookings.manage` holders when nobody is assigned. Link
     * `/app/bookings/{id}` (console route) by default.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function notifyExecutive(Booking $booking, string $title, string $body, string $dedupeKey, ?User $actor, string $type = self::BOOKING_CONFIRMED, bool $managersIfNone = false, ?string $link = null, array $payload = []): void
    {
        $exec = self::executiveId($booking);
        $ids = $exec !== null ? [$exec] : ($managersIfNone ? PermissionHolders::activeInternalUserIds('bookings.manage') : []);
        Outbox::toUsers($type, $ids, $title, $body, $link ?? "/app/bookings/{$booking->id}", $dedupeKey, $actor, $payload + self::payload($booking));
    }

    /**
     * Notifies every active internal holder of a permission (mock `usersWith`).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function notifyHolders(Booking $booking, string $permission, string $title, string $body, string $dedupeKey, ?User $actor, string $type = self::BOOKING_CONFIRMED, ?string $link = null, array $payload = []): void
    {
        Outbox::toUsers($type, PermissionHolders::activeInternalUserIds($permission), $title, $body, $link ?? "/app/bookings/{$booking->id}", $dedupeKey, $actor, $payload + self::payload($booking));
    }

    /**
     * Customer notification intent (spec § 6): `bookingConfirmed`,
     * `bookingChanged`, `serviceCompleted`, `reviewRequest`. `$payload`
     * may carry `title` / `body` to override the default texts; it is
     * stored with `bookingId`, `eventId`, `reference` added. Each call is a
     * new row unless `$dedupeKey` is given.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function customerOutbox(Booking $booking, string $type, array $payload = [], ?string $dedupeKey = null): void
    {
        $service = CatalogNames::service($booking->service_category_id);
        [$title, $body] = self::CUSTOMER_TEXTS[$type] ?? ['Booking {ref}', 'There is an update to your booking.'];
        $fill = fn (string $s): string => strtr($s, ['{ref}' => $booking->reference, '{service}' => $service]);
        $title = is_string($payload['title'] ?? null) ? $payload['title'] : $fill($title);
        $body = is_string($payload['body'] ?? null) ? $payload['body'] : $fill($body);
        unset($payload['title'], $payload['body']);

        Outbox::toCustomer(
            $type,
            $booking->customer_id,
            $title,
            $body,
            "/bookings/{$booking->id}",
            $dedupeKey ?? "{$type}:{$booking->id}:".strtolower((string) Str::ulid()),
            $payload + self::payload($booking),
        );
    }

    /**
     * Opens an automatic task about the booking (no-op when one with the key
     * is open). Use keys `{step}:{bookingId}` (BW § 16).
     */
    public static function openTask(Booking $booking, string $autoKey, string $title, ?string $description, ?string $assigneeId, Priority $priority = Priority::Normal, int $dueInHours = 24): void
    {
        app(AutoTasks::class)->open(
            $autoKey,
            $title,
            $description,
            $booking->event_id,
            ['type' => 'booking', 'id' => $booking->id, 'label' => $booking->reference],
            $assigneeId,
            $priority,
            $dueInHours,
        );
    }

    /** Completes the open task with this key, if any. */
    public static function completeTask(string $autoKey, ?string $note = null): void
    {
        app(AutoTasks::class)->complete($autoKey, $note);
    }

    /**
     * Retitles the open task with this key (and optionally its due time and
     * priority), e.g. `confirm-booking:{id}` once the partner confirmed.
     * Returns false when no such task is open.
     */
    public static function retitleTask(string $autoKey, string $title, ?int $dueInHours = null, ?Priority $priority = null): bool
    {
        $now = Carbon::now();
        $changes = ['title' => mb_substr($title, 0, 255), 'version' => DB::raw('version + 1'), 'updated_at' => $now];
        if ($dueInHours !== null) {
            $changes['due_at'] = $now->copy()->addHours($dueInHours);
        }
        if ($priority !== null) {
            $changes['priority'] = $priority->value;
        }

        return DB::table('tasks')->where('auto_key', $autoKey)->whereIn('status', TaskStatus::openValues())->update($changes) > 0;
    }

    /** The booking's executive, else the event's. */
    public static function executiveId(Booking $booking): ?string
    {
        if ($booking->assigned_executive_id !== null) {
            return $booking->assigned_executive_id;
        }
        /** @var string|null $id */
        $id = DB::table('events')->where('id', $booking->event_id)->value('assigned_executive_id');

        return $id;
    }

    /** First active internal holder of a permission by name (mock "first manager"), or null. */
    public static function firstHolder(string $permission, ?string $excludeUserId = null): ?string
    {
        return ProposalEffects::approver($permission, $excludeUserId);
    }

    /** The executive, else the first `bookings.manage` holder (mock `exec ?? first manager`). */
    public static function executiveOrManager(Booking $booking): ?string
    {
        return self::executiveId($booking) ?? self::firstHolder('bookings.manage');
    }

    /** @return array{bookingId: string, eventId: string, reference: string} */
    private static function payload(Booking $booking): array
    {
        return ['bookingId' => $booking->id, 'eventId' => $booking->event_id, 'reference' => $booking->reference];
    }
}
