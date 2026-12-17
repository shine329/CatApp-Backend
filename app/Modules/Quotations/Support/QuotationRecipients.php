<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;

/**
 * Notification recipients and task assignees for quotations (M2 spec § 4.3,
 * § 4.4, § 7.3; mock `reviewersFor` / `primaryReviewers`).
 */
final class QuotationRecipients
{
    /**
     * Who hears about a submission: the event's executive plus every active
     * `quotations.approve` holder.
     *
     * @return list<string>
     */
    public static function reviewers(Event $event): array
    {
        $ids = PermissionHolders::activeInternalUserIds('quotations.approve');
        $exec = self::activeExecutive($event);
        if ($exec !== null) {
            array_unshift($ids, $exec);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Who hears about a partner's response: the event's executive when
     * active, else the active `quotations.approve` holders.
     *
     * @return list<string>
     */
    public static function primaryReviewers(Event $event): array
    {
        $exec = self::activeExecutive($event);

        return $exec !== null ? [$exec] : PermissionHolders::activeInternalUserIds('quotations.approve');
    }

    /** Decision 16: the first active holder of the permission by name, excluding the maker. */
    public static function firstHolderExcept(string $permission, ?string $excludeUserId): ?string
    {
        $ids = PermissionHolders::activeInternalUserIds($permission);
        if ($ids === []) {
            return null;
        }

        /** @var string|null $id */
        $id = User::query()
            ->whereIn('id', $ids)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->orderBy('name')
            ->orderBy('id')
            ->value('id');

        return $id;
    }

    private static function activeExecutive(Event $event): ?string
    {
        if ($event->assigned_executive_id === null) {
            return null;
        }

        $active = User::query()
            ->whereKey($event->assigned_executive_id)
            ->where('status', UserStatus::Active->value)
            ->exists();

        return $active ? $event->assigned_executive_id : null;
    }
}
