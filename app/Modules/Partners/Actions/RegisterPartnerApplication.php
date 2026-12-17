<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\DocumentType;
use App\Modules\Partners\Domain\PartnerSource;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerActors;
use App\Modules\Partners\Support\PartnerInput;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * `POST /public/partner-applications` (mock `registerPartnerApplication`,
 * spec § 5.4). Creates an `applied` / `pending` partner, its documents and
 * an `invited` partner user holding the chosen password. The user cannot
 * sign in until staff approve the partner (§ 5.6).
 */
final class RegisterPartnerApplication
{
    private const KEYS = ['businessName', 'contactName', 'phone', 'email', 'city', 'address', 'services', 'serviceAreas', 'description', 'yearsOfExperience', 'location'];

    public function __construct(private readonly CreatePartner $createPartner) {}

    /** @param array<string, mixed> $input */
    public function __invoke(array $input): ServicePartner
    {
        // 1. Password.
        $password = $input['password'] ?? null;
        if (! is_string($password) || mb_strlen($password) < 8) {
            HttpError::throw(422, 'Use at least 8 characters for the password.', ['password' => ['Too short']]);
        }
        if (strlen($password) > 72) {
            HttpError::throw(422, 'Use at most 72 characters for the password.', ['password' => ['Too long']]);
        }

        // 2. Email free among logins.
        $email = is_string($input['email'] ?? null) ? mb_strtolower(trim($input['email'])) : '';
        if ($email !== '' && User::query()->where('email', $email)->exists()) {
            HttpError::throw(409, 'An account with this email already exists.', ['email' => ['Duplicate']]);
        }

        // 3. Partner fields: the console sends service ids and city names.
        $ids = $input['serviceCategoryIds'] ?? null;
        $areas = $input['serviceAreas'] ?? [];
        $values = PartnerInput::validate([
            ...array_intersect_key($input, array_flip(self::KEYS)),
            'services' => is_array($ids) ? array_map(fn ($id) => is_string($id) ? ['serviceCategoryId' => $id] : $id, $ids) : $ids,
            'serviceAreas' => is_array($areas)
                ? array_values(array_map(
                    // City names (radius 25 km) or ServiceArea objects with a picked place.
                    fn ($c) => is_string($c) ? ['city' => $c, 'radiusKm' => 25] : $c,
                    array_filter($areas, fn ($c) => is_array($c) || (is_string($c) && trim($c) !== '')),
                ))
                : $areas,
        ], self::KEYS, creating: true, activeServicesOnly: true);
        $values['dailyCapacity'] = 1;
        CreatePartner::assertEmailFree((string) $values['email']);

        // 4. Documents: ids of unlinked `partner_registration` uploads.
        $attachments = self::documents($input['documents'] ?? []);

        try {
            return DB::transaction(function () use ($values, $password, $attachments): ServicePartner {
                $partner = $this->createPartner->create($values, PartnerSource::SelfRegistration, null, PartnerActors::SELF_REGISTRATION);

                foreach ($attachments as $attachment) {
                    PartnerDocument::query()->create([
                        'partner_id' => $partner->id,
                        'type' => DocumentType::Other,
                        'label' => mb_substr($attachment->original_name, 0, 255),
                        'attachment_id' => $attachment->id,
                        'status' => DocumentStatus::Submitted,
                    ]);
                }

                $user = User::query()->create([
                    'name' => $partner->contact_name,
                    'email' => $partner->email,
                    'password' => $password,
                    'status' => UserStatus::Invited,
                    'workspace' => Workspace::Partner,
                    'partner_id' => $partner->id,
                    'avatar_color' => $partner->logo_color,
                ]);
                $user->syncRoleKeys(['service_partner']);

                Audit::record('user.created_by_registration', $user, after: ['roles' => ['service_partner'], 'partnerId' => $partner->id], entityLabel: $user->name);

                return $partner;
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a race with another registration for the same email or file.
            HttpError::throw(409, 'An account with this email already exists.', ['email' => ['Duplicate']]);
        }
    }

    /** @return list<Attachment> */
    private static function documents(mixed $documents): array
    {
        if ($documents === null) {
            return [];
        }
        /** @var int $max */
        $max = config('partners.registration.max_documents', 10);
        if (! is_array($documents) || count($documents) > $max) {
            HttpError::throw(422, "Attach at most {$max} documents.", ['documents' => ['Too many']]);
        }

        $ids = [];
        foreach ($documents as $doc) {
            // Only `id` is read: the console sends whole Attachment objects.
            $id = is_array($doc) ? ($doc['id'] ?? null) : $doc;
            if (! is_string($id) || strlen($id) !== 26) {
                HttpError::throw(422, 'One of the documents could not be found.', ['documents' => ['Not found']]);
            }
            $ids[$id] = true;
        }
        if ($ids === []) {
            return [];
        }

        $found = Attachment::query()
            ->whereIn('id', array_keys($ids))
            ->where('purpose', 'partner_registration')
            ->whereNull('owner_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('partner_documents')->whereColumn('partner_documents.attachment_id', 'attachments.id'))
            ->get();
        if ($found->count() !== count($ids)) {
            HttpError::throw(422, 'One of the documents could not be found.', ['documents' => ['Not found']]);
        }

        return array_values($found->all());
    }
}
