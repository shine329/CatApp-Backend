<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\PartnerAvailability;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Quotations\Models\Quotation;
use App\Modules\Quotations\Support\QuotationSummaries;
use App\Modules\Sourcing\Models\QuotationRequest;
use App\Modules\Sourcing\Support\InvitationViews;
use App\Modules\Sourcing\Support\PartnerStats;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `PartnerDetail` (spec § 5.3). Invitations, quotations and stats come
 * from M2; bookings/reviews/settlements arrive in M3, tickets in M4: `[]` until then.
 * `users[].title` carries the user's status, as the mock does (§ 11 C10).
 *
 * @property ServicePartner $resource
 */
final class PartnerDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;
        $stats = PartnerStats::for($p->id);

        return [
            'partner' => (new ServicePartnerResource($p, 'admin'))->toArray($request),
            'stats' => [
                'requests' => $stats['requests'],
                'quotes' => $stats['quotes'],
                'responseRate' => $stats['responseRate'],
                'avgResponseHours' => $stats['avgResponseHours'],
                // Bookings arrive in M3.
                'bookings' => 0,
                'completed' => $stats['completed'],
                'cancelled' => 0,
                'conversion' => null,
            ],
            'invitations' => self::invitations($p),
            // Submitted quotations only; the partner's working draft stays hidden (M2 decision 11).
            'quotations' => Quotation::query()
                ->where('partner_id', $p->id)
                ->where('current_version', '>', 0)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Quotation $q): array => QuotationSummaries::one($q))
                ->values()
                ->all(),
            'bookings' => [],
            'reviews' => [],
            'availability' => PartnerAvailability::query()
                ->where('partner_id', $p->id)
                ->orderBy('date')
                ->get()
                ->map(fn (PartnerAvailability $a): array => $a->toApi())
                ->values()
                ->all(),
            'settlements' => [],
            'tickets' => [],
            'activity' => PartnerActivity::forPartner($p, 100),
            'users' => User::query()
                ->where('partner_id', $p->id)
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'avatar_color', 'status'])
                ->map(fn (User $u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'avatarColor' => $u->avatar_color,
                    'title' => $u->status->value,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * The partner's invitations, newest first, each with its event's name and date
     * (console `InvitationView & {eventName, eventDate?}`).
     *
     * @return list<array<string, mixed>>
     */
    private static function invitations(ServicePartner $p): array
    {
        $invitations = array_values(QuotationRequest::query()
            ->where('partner_id', $p->id)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get()
            ->all());
        if ($invitations === []) {
            return [];
        }

        $events = Event::query()
            ->whereIn('id', array_values(array_unique(array_map(fn (QuotationRequest $i): string => $i->event_id, $invitations))))
            ->get(['id', 'name', 'date'])
            ->keyBy('id');

        $views = InvitationViews::present($invitations);
        foreach ($views as $n => $view) {
            $event = $events->get($invitations[$n]->event_id);
            if (! $event instanceof Event) {
                $views[$n]['eventName'] = '';

                continue;
            }
            $views[$n]['eventName'] = $event->name;
            if ($event->date !== null) {
                $views[$n]['eventDate'] = $event->date->toDateString();
            }
        }

        return $views;
    }
}
