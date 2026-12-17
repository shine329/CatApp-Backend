<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Models\Proposal;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Staff record rule for proposals (M2 spec § 4.5, § 5): a proposal inherits
 * its event's `canSeeEvent`. Missing or out of scope → `404 "Proposal not
 * found."` (the event is not revealed).
 */
final class ProposalAccess
{
    public function __construct(private readonly EventVisibility $visibility) {}

    /** @return array{0: Proposal, 1: Event} */
    public function findOrFail(string $id, User $viewer, bool $lock = false): array
    {
        $proposal = strlen($id) !== 26 ? null : Proposal::query()
            ->whereKey(strtolower($id))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
        $event = $proposal !== null ? Event::query()->find($proposal->event_id) : null;
        if ($proposal === null || $event === null || ! $this->visibility->canSee($viewer, $event)) {
            throw new HttpException(404, Proposal::NOT_FOUND);
        }

        return [$proposal, $event];
    }
}
