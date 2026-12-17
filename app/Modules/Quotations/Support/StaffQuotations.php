<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Quotations\Models\Quotation;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff access to quotations (mock `visibleQuotation`, spec § 4.4): the
 * quotation exists, its event is visible to the caller and it has at least
 * one version (drafts stay private to the partner) — else 404
 * "Quotation not found.".
 */
final class StaffQuotations
{
    public function __construct(private readonly EventVisibility $visibility) {}

    public function find(string $id, User $user, bool $lock = false): Quotation
    {
        $query = Quotation::query()->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $q = $query->first();
        if ($q === null || $q->current_version < 1) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }
        $event = Event::query()->find($q->event_id);
        if ($event === null || ! $this->visibility->canSee($user, $event)) {
            throw new HttpException(404, Quotation::NOT_FOUND);
        }
        $q->setRelation('event', $event);

        return $q;
    }
}
