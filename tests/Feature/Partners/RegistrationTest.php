<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;

beforeEach(function () {
    partnersSeedServices();
    partnersFakeStorage();
});

function partnersRegistration(array $overrides = []): array
{
    return [
        'businessName' => 'Lens Craft',
        'contactName' => 'Meera Nair',
        'phone' => '+91 98950 11111',
        'email' => 'Meera@LensCraft.test',
        'password' => 'a-strong-password',
        'city' => 'Kochi',
        'address' => 'Kakkanad',
        'serviceCategoryIds' => ['photography'],
        'serviceAreas' => ['Thrissur', ' ', 'Kottayam'],
        'description' => 'Candid wedding photography',
        'yearsOfExperience' => 6,
        'documents' => [],
        ...$overrides,
    ];
}

it('registers an applied partner with an invited user and returns the reference', function () {
    $verifier = partnersStaffWith(['partners.verify']);
    $doc = $this->post('/api/v1/public/uploads', ['file' => partnersPdf('licence.pdf'), 'purpose' => 'partner_registration'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');

    $res = $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['documents' => [$doc]]), ['Idempotency-Key' => 'register-0001'])
        ->assertCreated();
    $reference = $res->json('data.reference');
    expect($reference)->toMatch('/^PTN-\d{4}-\d{4}$/')->and($res->json('data'))->toBe(['reference' => $reference]);

    $partner = ServicePartner::query()->where('reference', $reference)->firstOrFail();
    expect($partner->verification_status)->toBe(VerificationStatus::Applied)
        ->and($partner->account_status)->toBe(AccountStatus::Pending)
        ->and($partner->source->value)->toBe('self_registration')
        ->and($partner->email)->toBe('meera@lenscraft.test')
        ->and($partner->daily_capacity)->toBe(1)
        ->and($partner->service_areas)->toBe([['city' => 'Thrissur', 'radiusKm' => 25], ['city' => 'Kottayam', 'radiusKm' => 25]])
        ->and($partner->verificationHistory()->first()->by_name)->toBe('Partner (self-registration)');

    $documents = $partner->documents()->get();
    expect($documents)->toHaveCount(1)
        ->and($documents[0]->type->value)->toBe('other')
        ->and($documents[0]->label)->toBe('licence.pdf')
        ->and($documents[0]->status->value)->toBe('submitted');

    $user = User::query()->where('email', 'meera@lenscraft.test')->firstOrFail();
    expect($user->status)->toBe(UserStatus::Invited)
        ->and($user->partner_id)->toBe($partner->id)
        ->and($user->avatar_color)->toBe($partner->logo_color)
        ->and($user->roles()->pluck('key')->all())->toBe(['service_partner']);

    expect(AuditLog::query()->where('action', 'user.created_by_registration')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'partner.created')->value('actor_type'))->toBe('system');
    expect(collect(partnersOutbox())->pluck('recipient_id')->all())->toBe([$verifier->id]);

    // Replay with the same key returns the same answer without a second partner.
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['documents' => [$doc]]), ['Idempotency-Key' => 'register-0001'])
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    expect(ServicePartner::query()->count())->toBe(1);

    // The applicant cannot sign in before approval.
    $this->postJson('/api/v1/auth/login', ['email' => 'meera@lenscraft.test', 'password' => 'a-strong-password'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Your partner application is under review. We will email you when it is approved.');
});

it('applies the registration rules in order', function () {
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['password' => 'short']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Use at least 8 characters for the password.')
        ->assertJsonPath('errors.password', ['Too short']);

    $existing = staffUser();
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['email' => strtoupper($existing->email)]))
        ->assertStatus(409)
        ->assertJsonPath('message', 'An account with this email already exists.')
        ->assertJsonPath('errors.email', ['Duplicate']);

    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['serviceCategoryIds' => ['fireworks'], 'phone' => '1']))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Please correct the highlighted fields.')
        ->assertJsonPath('errors.services', ['Unknown service: fireworks'])
        ->assertJsonPath('errors.phone', ['Enter a 10-digit mobile number']);

    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['serviceCategoryIds' => []]))
        ->assertUnprocessable()->assertJsonPath('errors.services', ['Choose at least one service']);

    expect(ServicePartner::query()->count())->toBe(0)->and(User::query()->where('workspace', 'partner')->count())->toBe(0);
});

it('accepts only unlinked partner_registration uploads as documents', function () {
    $staff = staffUser();
    $wrongPurpose = partnersAttachment('partner_document', $staff);
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['documents' => [['id' => $wrongPurpose->id]]]))
        ->assertUnprocessable()->assertJsonPath('message', 'One of the documents could not be found.');

    $doc = partnersAttachment('partner_registration');
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['documents' => [['id' => $doc->id]]]))->assertCreated();

    // Already linked to the first application.
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['email' => 'second@x.test', 'documents' => [['id' => $doc->id]]]))
        ->assertUnprocessable()->assertJsonPath('message', 'One of the documents could not be found.');

    $many = array_map(fn () => ['id' => partnersAttachment('partner_registration')->id], range(1, 11));
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['email' => 'third@x.test', 'documents' => $many]))
        ->assertUnprocessable();
});

it('throttles applications to five an hour per IP', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/public/partner-applications', partnersRegistration(['password' => 'short']))->assertUnprocessable();
    }
    $this->postJson('/api/v1/public/partner-applications', partnersRegistration())->assertStatus(429);
});

it('signs in approved partner users and puts the partner in the AuthContext', function () {
    $partner = partnersMake(['business_name' => 'Bloom Decor']);
    $user = partnersUserFor($partner);

    partnersSignIn($user);
    $this->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('data.partner', ['id' => $partner->id, 'businessName' => 'Bloom Decor', 'verification' => 'verified', 'accountStatus' => 'active'])
        ->assertJsonPath('data.workspaces', ['partner']);
});

it('omits the partner key for internal users', function () {
    $this->actingAs(staffUser(), 'staff')->getJson('/api/v1/auth/me')->assertOk()->assertJsonMissingPath('data.partner');
});

it('refuses sign-in for a pending or suspended partner whatever the user status', function (string $account, string $message) {
    $partner = partnersMake(['account_status' => AccountStatus::from($account), 'verification_status' => $account === 'pending' ? VerificationStatus::UnderReview : VerificationStatus::Verified]);
    $user = partnersUserFor($partner, UserStatus::Active);

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
        ->assertForbidden()->assertJsonPath('message', $message);
})->with([
    'pending' => ['pending', 'Your partner application is under review. We will email you when it is approved.'],
    'suspended' => ['suspended', 'This partner account is suspended. Contact CatApp partner relations.'],
]);
