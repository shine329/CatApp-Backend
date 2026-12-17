<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Actions\Support\ChangedBy;
use App\Modules\Events\Actions\Support\ServiceRequests;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\ActivityActor;
use App\Modules\Events\Support\CatalogNames;
use App\Modules\Events\Support\Errors;
use App\Modules\Events\Support\EventActivity;
use App\Modules\Events\Support\EventStatusRefresher;
use App\Modules\Events\Support\EventVisibility;
use App\Modules\Identity\Models\User;
use App\Modules\Sourcing\Integration\InvitationLifecycle;
use App\Shared\Http\Concurrency\VersionCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `PUT /admin/service-requests/{id}/requirements` (mock `updateRequirements`):
 * unknown → 404 "Service request not found."; event access (404); optional
 * service-request version (spec § 6.7); cancelled → 409; reason required
 * (422). Appends a revision and sets answers/notes; audit
 * `service_request.requirements_changed`; internal activity. Material changes
 * notify every active user of partners with a live or quoted invitation
 * (outbox `quotation_request`, M2 spec § 7.6).
 */
final class UpdateRequirements
{
    public const CANCELLED = 'This service was cancelled.';

    public function __construct(
        private readonly EventVisibility $visibility,
        private readonly EventStatusRefresher $status,
    ) {}

    public function __invoke(Request $request, string $id, User $actor): void
    {
        $sr = $this->visibility->findServiceRequestOrFail($id, $actor);
        VersionCheck::assert($request, $sr);

        $answers = $request->input('answers', []);
        if (! is_array($answers) || ($answers !== [] && array_is_list($answers)) || count($answers) > 200) {
            throw Errors::invalid(['answers' => ['Send the answers as an object keyed by field id']]);
        }
        $notes = $request->input('notes', '');
        $notes = is_string($notes) ? trim($notes) : '';
        if (mb_strlen($notes) > 2000) {
            throw Errors::invalid(['notes' => ['Use at most 2000 characters']]);
        }
        $reason = $request->input('reason');
        $reason = is_string($reason) ? trim($reason) : '';
        $material = filter_var($request->input('material', false), FILTER_VALIDATE_BOOL);
        /** @var array<string, mixed> $answers */
        DB::transaction(function () use ($sr, $answers, $notes, $reason, $material, $actor, $request): void {
            /** @var ServiceRequest $locked */
            $locked = ServiceRequest::query()->whereKey($sr->id)->lockForUpdate()->firstOrFail();
            VersionCheck::assert($request, $locked);
            if ($locked->isCancelled()) {
                throw Errors::conflict(self::CANCELLED);
            }
            if ($reason === '') {
                throw Errors::invalid(['reason' => ['Required']], 'Explain what changed.');
            }
            if (mb_strlen($reason) > 1000) {
                throw Errors::invalid(['reason' => ['Use at most 1000 characters']]);
            }

            $before = $locked->answers;
            $revision = ServiceRequests::appendRevision($locked, $answers, $notes, ChangedBy::staff($actor), $reason, $material);
            if ($material) {
                InvitationLifecycle::requirementsChanged($locked, $reason, $revision->version, $actor);
            }
            $locked->answers = $answers;
            $locked->notes = $notes;
            $locked->save();

            /** @var Event $event */
            $event = Event::query()->findOrFail($locked->event_id);
            $event->touch();

            Audit::record('service_request.requirements_changed', $locked, before: $before, after: $answers, reason: $reason, entityLabel: $locked->reference);
            $service = CatalogNames::service($locked->service_category_id);
            EventActivity::record(
                $event->id,
                'service_request',
                $locked->id,
                "Requirements updated: {$service}",
                $reason.($material ? ' — invited partners notified; submitted quotations were kept unchanged' : ''),
                ActivityActor::staff($actor),
            );

            $this->status->refresh($event);
        });
    }
}
