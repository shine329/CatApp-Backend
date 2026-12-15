<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\App;

use App\Modules\Audit\Audit;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\ServiceRequest;
use App\Modules\Events\Support\AppEventAccess;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\CustomerAccount;
use Illuminate\Support\Facades\DB;

/**
 * `DELETE /app/events/{id}` (spec § 6.6): drafts only (409 otherwise). Hard
 * delete of the event, its service requests (with revisions) and file links;
 * the uploads themselves stay. Audit `event.draft_deleted`.
 */
final class DeleteAppDraft
{
    public const NOT_DRAFT = 'Only drafts can be deleted.';

    public function __construct(private readonly AppEventAccess $access) {}

    public function __invoke(CustomerAccount $account, string $id): void
    {
        DB::transaction(function () use ($account, $id): void {
            $event = $this->access->findOrFail($account, $id, lock: true);
            if (! $event->is_draft) {
                throw Errors::conflict(self::NOT_DRAFT);
            }

            $after = ['name' => $event->name, 'categoryId' => $event->category_id];
            $srIds = ServiceRequest::query()->where('event_id', $event->id)->pluck('id')->all();
            DB::table('requirement_revisions')->whereIn('service_request_id', $srIds)->delete();
            DB::table('service_request_attachments')->whereIn('service_request_id', $srIds)->delete();
            ServiceRequest::query()->where('event_id', $event->id)->delete();
            DB::table('event_attachments')->where('event_id', $event->id)->delete();
            DB::table('tasks')->where('event_id', $event->id)->delete();

            Audit::record('event.draft_deleted', $event, before: $after, actor: $account, entityLabel: 'Draft');
            Event::query()->whereKey($event->id)->delete();
        });
    }
}
