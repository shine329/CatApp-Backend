<?php

declare(strict_types=1);

namespace App\Modules\Bookings\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Bookings\Domain\BookingStatus;
use App\Modules\Bookings\Domain\RevisionKind;
use App\Modules\Bookings\Models\Booking;
use App\Modules\Bookings\Support\BookingActor;
use App\Modules\Bookings\Support\BookingEffects;
use App\Modules\Events\Domain\Priority;
use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Proposals\Models\AcceptedLine;
use App\Modules\Proposals\Models\CustomerDecision;
use App\Modules\Proposals\Models\Proposal;
use App\Modules\Proposals\Models\ProposalVersion;
use App\Modules\Quotations\Models\Quotation;
use App\Shared\Money\Money;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Turns one accepted proposal line into a booking (M3 spec § 3; mock
 * `recordDecision` booking block, prp:425–457). Called by
 * `RecordCustomerDecision` inside its transaction for every new accepted
 * line, and by the backfill for M2 lines.
 *
 *   - figures from the line: `agreed_amount`, `partner_payable`, margin = the
 *     line's `commission` (agreed − payable);
 *   - package name and inclusions from the pinned quotation version, plus
 *     `"Optional: {title}"` per selected extra of the line (titles from the
 *     proposal package);
 *   - date, start time, location (`"{venue}, {location}"`) and executive from the event;
 *   - status `confirmation_pending`, partner not reconfirmed;
 *   - revision `created` "Created from {proposalRef} v{n} ({decision kind})"
 *     after `{agreedAmount, partnerPayable}`; audit `booking.created`;
 *     customer-visible activity "Booking {ref} created — confirmation pending";
 *   - task `confirm-booking:{bookingId}` "Reconfirm partner and confirm
 *     booking {ref}" (executive, high, 24 h). An open M2 task
 *     `confirm-booking:{acceptedLineId}` is re-keyed to it in place (keeps
 *     assignee and history); otherwise a new task is opened;
 *   - `accepted_lines.booking_id` is set.
 *
 * M3b: a quotation-source line (accepted directly in the app) has no
 * proposal or decision: extras titles come from the quotation version, the
 * booking gets `source = quotation` and the revision reads "Created from
 * quotation {ref} v{n} (accepted in the app)".
 *
 * Idempotent: a line that already has a booking returns it. A released line
 * is a programming error. A live booking on the same service → 409
 * "{title}: this service already has booking {ref}.". The caller recomputes
 * the event status.
 */
final class CreateBookingFromAcceptedLine
{
    public static function handle(AcceptedLine $line, BookingActor $actor, ?Carbon $createdAt = null): Booking
    {
        if ($line->booking_id !== null) {
            return Booking::query()->findOrFail($line->booking_id);
        }
        if ($line->released_at !== null) {
            throw new LogicException("Accepted line {$line->id} is released; it cannot become a booking.");
        }

        return DB::transaction(fn (): Booking => self::create($line, $actor, $createdAt ?? Carbon::now()));
    }

    private static function create(AcceptedLine $line, BookingActor $actor, Carbon $at): Booking
    {
        $existing = Booking::query()->where('service_request_id', $line->service_request_id)
            ->where('status', '!=', BookingStatus::Cancelled->value)->value('reference');
        if (is_string($existing)) {
            throw Errors::conflict("{$line->title}: this service already has booking {$existing}.");
        }

        $event = Event::query()->findOrFail($line->event_id);
        $direct = $line->source === AcceptedLine::SOURCE_QUOTATION;
        $proposal = $direct ? null : Proposal::query()->findOrFail((string) $line->proposal_id);
        $decision = $direct ? null : CustomerDecision::query()->findOrFail((string) $line->decision_id);
        $quotation = Quotation::query()->findOrFail($line->quotation_id);
        $qContent = $quotation->versionRow($line->quotation_version)->content ?? [];

        if ($direct) {
            $extras = self::quotationExtras($qContent, $line);
        } else {
            $pContent = ProposalVersion::query()->where('proposal_id', $line->proposal_id)->where('version', $line->proposal_version)->first()->content ?? [];
            $extras = self::extras($pContent, $line);
        }
        $scope = array_values(array_map('strval', array_filter((array) ($qContent['inclusions'] ?? []), 'is_scalar')));
        foreach ($extras as $title) {
            $scope[] = "Optional: {$title}";
        }
        $packageName = (string) ($qContent['packageName'] ?? '');

        $booking = new Booking;
        $booking->forceFill([
            'reference' => ReferenceNumbers::next('BKG', $at),
            'event_id' => $event->id,
            'customer_id' => $event->customer_id,
            'service_request_id' => $line->service_request_id,
            'service_category_id' => $line->service_category_id,
            'partner_id' => $line->partner_id,
            'accepted_line_id' => $line->id,
            'source' => $direct ? 'quotation' : 'proposal',
            'proposal_id' => $line->proposal_id,
            'proposal_version' => $line->proposal_version,
            'proposal_line_id' => $line->line_id,
            'quotation_id' => $line->quotation_id,
            'quotation_version' => $line->quotation_version,
            'decision_id' => $line->decision_id,
            'package_name' => mb_substr($packageName !== '' ? $packageName : $line->title, 0, 255),
            'scope' => $scope,
            'selected_optional_ids' => $line->optional_ids,
            'service_date' => $event->date,
            'start_time' => $event->start_time,
            'location' => mb_substr($event->venue_name !== null && $event->venue_name !== '' ? "{$event->venue_name}, {$event->location}" : $event->location, 0, 500),
            'agreed_amount' => $line->agreed_amount,
            'partner_payable' => $line->partner_payable,
            'margin' => $line->agreed_amount - $line->partner_payable,
            'status' => BookingStatus::ConfirmationPending,
            'partner_reconfirmed' => false,
            'assigned_executive_id' => $event->assigned_executive_id,
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        $line->booking_id = $booking->id;
        $line->save();

        BookingEffects::revision(
            $booking,
            RevisionKind::Created,
            $proposal !== null
                ? "Created from {$proposal->reference} v{$line->proposal_version} (".str_replace('_', ' ', $decision->kind->value).')'
                : "Created from quotation {$quotation->reference} v{$line->quotation_version} (accepted in the app)",
            null,
            ['agreedAmount' => $booking->agreed_amount, 'partnerPayable' => $booking->partner_payable],
            $actor,
            at: $at,
        );
        Audit::record('booking.created', $booking, after: [
            'source' => $booking->source,
            'proposal' => $proposal?->reference,
            'version' => $line->proposal_version,
            'quotation' => $quotation->reference,
            'quotationVersion' => $line->quotation_version,
            'agreedAmount' => $booking->agreed_amount,
        ], actor: $actor->user, entityLabel: $booking->reference);

        self::confirmTask($booking, $line);
        BookingEffects::activity($booking, "Booking {$booking->reference} created — confirmation pending", $line->title.' · '.Money::formatInr($booking->agreed_amount), $actor, customerVisible: true);

        return $booking;
    }

    /**
     * Titles of the line's selected extras, from the proposal package.
     *
     * @param  array<mixed>  $version
     * @return list<string>
     */
    private static function extras(array $version, AcceptedLine $line): array
    {
        if ($line->optional_ids === []) {
            return [];
        }
        $titles = [];
        foreach ((array) ($version['packages'] ?? []) as $pkg) {
            if (! is_array($pkg) || (string) ($pkg['id'] ?? '') !== $line->package_id) {
                continue;
            }
            foreach ((array) ($pkg['optional'] ?? []) as $o) {
                if (is_array($o) && in_array((string) ($o['id'] ?? ''), $line->optional_ids, true)) {
                    $titles[(string) $o['id']] = (string) ($o['title'] ?? '');
                }
            }
        }
        $out = [];
        foreach ($line->optional_ids as $id) {
            if (isset($titles[$id]) && $titles[$id] !== '') {
                $out[] = $titles[$id];
            }
        }

        return $out;
    }

    /**
     * Titles of a directly accepted quotation's selected extras, from the
     * quotation version (`optional_ids` are the quotation's extra ids).
     *
     * @param  array<mixed>  $content
     * @return list<string>
     */
    private static function quotationExtras(array $content, AcceptedLine $line): array
    {
        $titles = [];
        foreach ((array) ($content['optional'] ?? []) as $o) {
            if (is_array($o)) {
                $titles[(string) ($o['id'] ?? '')] = (string) ($o['title'] ?? '');
            }
        }
        $out = [];
        foreach ($line->optional_ids as $id) {
            if (($titles[$id] ?? '') !== '') {
                $out[] = $titles[$id];
            }
        }

        return $out;
    }

    /** Opens `confirm-booking:{bookingId}`, re-keying the M2 `confirm-booking:{lineId}` task when one is open. */
    private static function confirmTask(Booking $booking, AcceptedLine $line): void
    {
        $service = CatalogNames::service($booking->service_category_id);
        $partner = (string) ServicePartner::query()->whereKey($booking->partner_id)->value('business_name');
        $title = "Reconfirm partner and confirm booking {$booking->reference}";
        $description = "{$service} · {$partner}";

        $moved = DB::table('tasks')
            ->where('auto_key', "confirm-booking:{$line->id}")
            ->whereIn('status', TaskStatus::openValues())
            ->update([
                'auto_key' => "confirm-booking:{$booking->id}",
                'title' => $title,
                'description' => $description,
                'related_type' => 'booking',
                'related_id' => $booking->id,
                'related_label' => $booking->reference,
                'version' => DB::raw('version + 1'),
                'updated_at' => Carbon::now(),
            ]);
        if ($moved === 0) {
            BookingEffects::openTask($booking, "confirm-booking:{$booking->id}", $title, $description, $booking->assigned_executive_id, Priority::High, 24);
        }
    }
}
