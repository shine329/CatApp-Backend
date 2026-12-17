<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Actions\InviteUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\PartnerSource;
use App\Modules\Partners\Domain\VerificationAction;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\PartnerVerification;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActors;
use App\Modules\Partners\Support\PartnerInput;
use App\Modules\Partners\Support\PartnerNotifications;
use App\Modules\Partners\Support\PartnerRecipients;
use App\Modules\Partners\Support\PartnerWriter;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates a service partner: staff `POST /admin/partners` (mock
 * `createPartner`, spec § 5.3) and, through `RegisterPartnerApplication`, the
 * public self-registration (§ 5.4).
 *
 * Always `applied` / `pending` whatever the client sends. History `submitted`,
 * audit `partner.created`, notification to `partners.verify` holders.
 */
final class CreatePartner
{
    public const DUPLICATE_EMAIL = 'A partner with this email already exists.';

    public function __construct(private readonly InviteUser $inviteUser) {}

    /**
     * Staff create. `inviteUser: { name, email }` (decision 11) also invites a
     * partner login through the staff invitation flow.
     *
     * @param  array<string, mixed>  $input
     * @return array{partner: ServicePartner, invitedUser: User|null, inviteToken: string|null}
     */
    public function __invoke(User $actor, array $input): array
    {
        $keys = PartnerInput::STAFF_KEYS;
        if (! $actor->hasAnyPermission('commissions.manage', 'partners.verify')) {
            $keys = array_values(array_diff($keys, ['commission']));
        }
        $values = PartnerInput::validate($input, $keys, creating: true);

        $invite = null;
        if (array_key_exists('inviteUser', $input) && $input['inviteUser'] !== null) {
            $raw = $input['inviteUser'];
            if (! is_array($raw)) {
                HttpError::throw(422, 'Enter the name and email of the partner user.', ['inviteUser' => ['Invalid']]);
            }
            $invite = ['name' => InviteUser::name($raw['name'] ?? null), 'email' => InviteUser::email($raw['email'] ?? null)];
            InviteUser::assertEmailFree($invite['email']);
        }

        self::assertEmailFree((string) $values['email']);

        $result = DB::transaction(function () use ($actor, $values, $invite): array {
            $partner = $this->create($values, PartnerSource::AdminCreated, $actor, PartnerActors::name($actor));

            $invited = null;
            if ($invite !== null) {
                $invited = $this->inviteUser->partnerUser($actor, $partner->id, $invite['name'], $invite['email'], $partner->logo_color);
            }

            return ['partner' => $partner, 'invitedUser' => $invited['user'] ?? null, 'inviteToken' => $invited['token'] ?? null];
        });

        if ($result['invitedUser'] !== null && $result['inviteToken'] !== null) {
            InviteUser::sendEmail($result['invitedUser'], $result['inviteToken']);
        }

        return $result;
    }

    /**
     * Inserts the partner with its services, areas, packages and commission,
     * the `submitted` history row, the audit entry and the staff notification.
     * Call inside a transaction with validated values.
     *
     * @param  array<string, mixed>  $values  from PartnerInput::validate
     */
    public function create(array $values, PartnerSource $source, ?User $actor, string $byName): ServicePartner
    {
        try {
            $count = ServicePartner::query()->count();
            $partner = ServicePartner::query()->create([
                'reference' => ReferenceNumbers::next('PTN'),
                'business_name' => $values['businessName'],
                'contact_name' => $values['contactName'],
                'phone' => $values['phone'],
                'email' => $values['email'],
                'city' => $values['city'],
                'address' => $values['address'] ?? '',
                'service_areas' => $values['serviceAreas'] ?? [],
                'location_lat' => is_array($values['location'] ?? null) ? $values['location']['lat'] : null,
                'location_lng' => is_array($values['location'] ?? null) ? $values['location']['lng'] : null,
                'location_place_id' => is_array($values['location'] ?? null) ? $values['location']['placeId'] : null,
                'verification_status' => VerificationStatus::Applied,
                'account_status' => AccountStatus::Pending,
                'description' => $values['description'] ?? '',
                'years_of_experience' => $values['yearsOfExperience'] ?? null,
                'daily_capacity' => $values['dailyCapacity'] ?? 1,
                'source' => $source,
                'relationship_manager_id' => $values['relationshipManagerId'] ?? null,
                'logo_color' => $values['logoColor'] ?? ServicePartner::LOGO_COLORS[$count % count(ServicePartner::LOGO_COLORS)],
                'rating_count' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            HttpError::throw(409, self::DUPLICATE_EMAIL, ['email' => ['Duplicate']]);
        }

        // Child rows only; the scalar fields were set above.
        PartnerWriter::apply($partner, array_intersect_key($values, array_flip(['services', 'packages', 'commission'])), bumpVersion: false);

        PartnerVerification::query()->create([
            'partner_id' => $partner->id,
            'action' => VerificationAction::Submitted,
            'by_id' => $actor?->id,
            'by_name' => $byName,
            'at' => Carbon::now(),
        ]);

        Audit::record('partner.created', $partner, after: ['businessName' => $partner->business_name, 'source' => $source->value], entityLabel: $partner->reference);

        $services = is_array($values['services'] ?? null) ? count($values['services']) : 0;
        PartnerNotifications::send(
            PartnerRecipients::verifiers(),
            'New partner application: '.$partner->business_name,
            $partner->city.' · '.$services.' service(s)',
            '/app/partners/'.$partner->id,
            'partner_reg:'.$partner->id,
            $actor,
        );

        return $partner;
    }

    public static function assertEmailFree(string $email, ?string $exceptPartnerId = null): void
    {
        $taken = ServicePartner::query()
            ->where('email', mb_strtolower($email))
            ->when($exceptPartnerId !== null, fn ($q) => $q->whereKeyNot($exceptPartnerId))
            ->exists();
        if ($taken) {
            HttpError::throw(409, self::DUPLICATE_EMAIL, ['email' => ['Duplicate']]);
        }
    }
}
