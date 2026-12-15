<?php

declare(strict_types=1);

namespace App\Modules\Partners\Support;

use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionHolders;
use App\Modules\Partners\Models\ServicePartner;

/** Notification recipients for partner events (spec § 5.3, § 9.3). */
final class PartnerRecipients
{
    /**
     * Active internal users holding `partners.verify` (effective permissions).
     *
     * @return list<string>
     */
    public static function verifiers(): array
    {
        return PermissionHolders::activeInternalUserIds('partners.verify');
    }

    /**
     * The partner's users with status `active` (and `invited` too when asked:
     * verification updates reach applicants who cannot sign in yet).
     *
     * @return list<string>
     */
    public static function partnerUsers(ServicePartner $partner, bool $includeInvited = false): array
    {
        $statuses = [UserStatus::Active->value];
        if ($includeInvited) {
            $statuses[] = UserStatus::Invited->value;
        }

        /** @var list<string> $ids */
        $ids = User::query()->where('partner_id', $partner->id)->whereIn('status', $statuses)->orderBy('id')->pluck('id')->all();

        return $ids;
    }
}
