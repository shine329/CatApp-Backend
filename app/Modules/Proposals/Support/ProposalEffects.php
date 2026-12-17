<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Support;

use App\Modules\Events\Domain\TaskStatus;
use App\Modules\Events\Models\ActivityEntry;
use App\Modules\Events\Models\Task;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Proposal side-effect helpers (M2 spec § 7): notification types (each
 * module defines its own, § 7.4), approver choice for automatic tasks
 * (decision 16), prefix task completion and activity entries whose actor
 * name differs from the plain customer/staff name.
 */
final class ProposalEffects
{
    // Staff notification types (console `NotificationType`).
    public const QUOTATION_SUBMITTED = 'quotation_submitted';

    public const QUOTATION_APPROVED = 'quotation_approved';

    public const PROPOSAL_PUBLISHED = 'proposal_published';

    public const CUSTOMER_CLARIFICATION = 'customer_clarification';

    public const CUSTOMER_ACCEPTED = 'customer_accepted';

    // Customer notification types (design § 9.3).
    public const CUSTOMER_QUOTATION_PUBLISHED = 'quotationPublished';

    public const CUSTOMER_QUOTATION_REVISED = 'quotationRevised';

    public const CUSTOMER_QUOTATION_EXPIRING = 'quotationExpiring';

    public const CUSTOMER_SUPPORT_UPDATE = 'supportUpdate';

    /**
     * First active internal holder of the permission alphabetically by name,
     * excluding the maker (decision 16).
     */
    public static function approver(string $permission, ?string $excludeUserId): ?string
    {
        $ids = PermissionHolders::activeInternalUserIds($permission);
        if ($ids === []) {
            return null;
        }
        /** @var string|null $id */
        $id = User::query()->whereIn('id', $ids)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '<>', $excludeUserId))
            ->orderBy('name')->orderBy('id')
            ->value('id');

        return $id;
    }

    /** Completes every open automatic task whose key starts with `$prefix`. */
    public static function completeByPrefix(string $prefix, string $note): void
    {
        $now = Carbon::now();
        Task::query()
            ->where('auto_key', 'like', str_replace(['%', '_'], ['\%', '\_'], $prefix).'%')
            ->whereIn('status', TaskStatus::openValues())
            ->update([
                'status' => TaskStatus::Done->value,
                'completed_at' => $now,
                'completion_note' => $note,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);
    }

    /**
     * An activity entry with an explicit actor (e.g. a staff-recorded
     * customer decision: kind `customer`, name "{customer} via {staff}").
     * Same writes as `EventActivity::record`.
     */
    public static function activity(string $eventId, string $subjectType, string $subjectId, string $title, ?string $detail, string $actorKind, ?string $actorId, string $actorName, bool $internal): void
    {
        $now = Carbon::now();
        $entry = new ActivityEntry;
        $entry->event_id = $eventId;
        $entry->subject_type = $subjectType;
        $entry->subject_id = $subjectId;
        $entry->title = mb_substr($title, 0, 255);
        $entry->detail = $detail;
        $entry->actor_kind = $actorKind;
        $entry->actor_id = $actorId;
        $entry->actor_name = mb_substr($actorName, 0, 160);
        $entry->internal = $internal;
        $entry->created_at = $now;
        $entry->save();

        DB::table('events')->where('id', $eventId)->update(['last_activity_at' => $now, 'updated_at' => $now]);
    }
}
