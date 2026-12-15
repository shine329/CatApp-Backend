<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActivity;
use App\Modules\Partners\Support\PartnerInput;
use App\Modules\Partners\Support\PartnerWriter;
use Illuminate\Support\Facades\DB;

/**
 * `PATCH /partner/profile` (mock `updateOwnProfile`, spec § 5.5). Allowed
 * keys only; others are ignored. Changing `email` here changes the partner's
 * contact email, not the login email.
 */
final class UpdateOwnProfile
{
    /** @param array<string, mixed> $input */
    public function __invoke(User $actor, ServicePartner $partner, array $input): ServicePartner
    {
        if (array_key_exists('dailyCapacity', $input)) {
            $c = $input['dailyCapacity'];
            $n = is_int($c) ? $c : (is_string($c) && ctype_digit($c) ? (int) $c : null);
            if ($n === null || $n < 1 || $n > 50) {
                HttpError::throw(422, PartnerInput::CAPACITY_MESSAGE, ['dailyCapacity' => [PartnerInput::CAPACITY_MESSAGE]]);
            }
        }

        $values = PartnerInput::validate($input, PartnerInput::OWN_PROFILE_KEYS, creating: false);
        if (isset($values['email']) && $values['email'] !== $partner->email) {
            CreatePartner::assertEmailFree((string) $values['email'], $partner->id);
        }

        return DB::transaction(function () use ($actor, $partner, $values): ServicePartner {
            /** @var ServicePartner $locked */
            $locked = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            [, $after] = PartnerWriter::apply($locked, $values);

            if ($after !== []) {
                Audit::record('partner.profile_updated', $locked, after: $after, entityLabel: $locked->reference);
                PartnerActivity::record($locked, 'Partner updated their profile', implode(', ', array_keys($after)), $actor);
            }

            return $locked->refresh();
        });
    }
}
