<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Partners\Support\PartnerInput;
use App\Modules\Partners\Support\PartnerWriter;
use Illuminate\Support\Facades\DB;

/**
 * `PATCH /admin/partners/{id}` (mock `updatePartner`, spec § 5.3): explicit
 * allow-list; `commission` is silently ignored without `commissions.manage`
 * or `partners.verify`. Only changed keys are audited.
 */
final class UpdatePartner
{
    /** @param array<string, mixed> $input */
    public function __invoke(User $actor, ServicePartner $partner, array $input): ServicePartner
    {
        $keys = PartnerInput::STAFF_KEYS;
        if (! $actor->hasAnyPermission('commissions.manage', 'partners.verify')) {
            $keys = array_values(array_diff($keys, ['commission']));
        }
        $values = PartnerInput::validate($input, $keys, creating: false);

        if (isset($values['email']) && $values['email'] !== $partner->email) {
            CreatePartner::assertEmailFree((string) $values['email'], $partner->id);
        }

        return DB::transaction(function () use ($actor, $partner, $values): ServicePartner {
            /** @var ServicePartner $locked */
            $locked = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            [$before, $after] = PartnerWriter::apply($locked, $values);

            if ($after !== []) {
                Audit::record('partner.updated', $locked, before: $before, after: $after, entityLabel: $locked->reference);
                PartnerActivity::record($locked, 'Profile updated', implode(', ', array_keys($after)), $actor);
            }

            return $locked->refresh();
        });
    }
}
