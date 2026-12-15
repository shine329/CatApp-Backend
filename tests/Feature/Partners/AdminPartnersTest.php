<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Domain\Workspace;
use App\Modules\Identity\Mail\InvitationMail;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserInvitation;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Partners\Models\PartnerVerification;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    partnersSeedServices();
});

// ------------------------------------------------------------------ create

it('creates a partner as applied/pending with a PTN reference, history, audit and staff notification', function () {
    $verifier = partnersStaffWith(['partners.verify']);
    $staff = partnersStaffWith(['partners.view', 'partners.manage']);

    $res = $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', partnersInput([
        'verification' => 'verified',
        'accountStatus' => 'active',
    ]))->assertCreated();

    $data = $res->json('data');
    expect($data['reference'])->toMatch('/^PTN-\d{4}-\d{4}$/')
        ->and($data['verification'])->toBe('applied')
        ->and($data['accountStatus'])->toBe('pending')
        ->and($data['source'])->toBe('admin_created')
        ->and($data['email'])->toBe('hello@malabar.test')
        ->and($data['phone'])->toBe('+919847012345')
        ->and($data['services'])->toBe([['serviceCategoryId' => 'catering', 'startingPrice' => 45000]])
        ->and($data['serviceAreas'])->toBe([['city' => 'Thrissur', 'radiusKm' => 40]])
        ->and($data['dailyCapacity'])->toBe(3)
        ->and($data['logoColor'])->toBe('#C44B58')
        ->and($data['bankDetailsOnFile'])->toBeFalse()
        ->and($data['internalNotes'])->toBe([])
        ->and($data['version'])->toBe(1)
        ->and($data['verificationHistory'][0])->toMatchArray(['action' => 'submitted', 'byId' => $staff->id, 'byName' => $staff->name]);

    expect(AuditLog::query()->where('action', 'partner.created')->where('entity_id', $data['id'])->value('after'))
        ->toEqual(['businessName' => 'Malabar Caterers', 'source' => 'admin_created']);

    $outbox = partnersOutbox();
    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]->recipient_id)->toBe($verifier->id)
        ->and($outbox[0]->title)->toBe('New partner application: Malabar Caterers')
        ->and($outbox[0]->body)->toBe('Kochi · 1 service(s)')
        ->and($outbox[0]->link)->toBe('/app/partners/'.$data['id']);
});

it('validates create with the console messages', function () {
    $staff = partnersStaffWith(['partners.manage']);

    $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', [
        'businessName' => ' ', 'phone' => '12345', 'email' => 'nope', 'services' => [],
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Please correct the highlighted fields.')
        ->assertJsonPath('errors.businessName', ['Business name is required'])
        ->assertJsonPath('errors.contactName', ['Contact name is required'])
        ->assertJsonPath('errors.phone', ['Enter a 10-digit mobile number'])
        ->assertJsonPath('errors.email', ['Enter a valid email'])
        ->assertJsonPath('errors.city', ['City is required'])
        ->assertJsonPath('errors.services', ['Choose at least one service']);

    $this->postJson('/api/v1/admin/partners', partnersInput(['services' => [['serviceCategoryId' => 'nope']], 'dailyCapacity' => 51]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.services', ['Unknown service: nope'])
        ->assertJsonPath('errors.dailyCapacity', ['Daily capacity must be 1–50.']);

    $this->postJson('/api/v1/admin/partners', partnersInput(['relationshipManagerId' => partnerUser()->id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.relationshipManagerId', ['Choose an active staff member']);
});

it('refuses a duplicate partner email with 409 (case-insensitive)', function () {
    $staff = partnersStaffWith(['partners.manage']);
    $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', partnersInput())->assertCreated();

    $this->postJson('/api/v1/admin/partners', partnersInput(['email' => 'HELLO@malabar.TEST']))
        ->assertStatus(409)
        ->assertJsonPath('message', 'A partner with this email already exists.')
        ->assertJsonPath('errors.email', ['Duplicate']);
});

it('stores commission only for holders of commissions.manage or partners.verify', function () {
    $commission = ['model' => 'percentage', 'rate' => 1200, 'effectiveFrom' => '2026-12-01'];

    $manager = partnersStaffWith(['partners.manage']);
    $id = $this->actingAs($manager, 'staff')->postJson('/api/v1/admin/partners', partnersInput(['commission' => $commission]))
        ->assertCreated()->assertJsonMissingPath('data.commission')->json('data.id');
    expect(CommissionAgreement::query()->where('partner_id', $id)->exists())->toBeFalse();

    forgetGuards();
    $finance = partnersStaffWith(['partners.manage', 'commissions.manage']);
    $this->actingAs($finance, 'staff')->postJson('/api/v1/admin/partners', partnersInput(['email' => 'b@x.test', 'commission' => $commission]))
        ->assertCreated()
        ->assertJsonPath('data.commission', ['model' => 'percentage', 'rate' => 1200, 'effectiveFrom' => '2026-12-01']);
});

it('needs partners.manage to create and partners.view to list', function () {
    $this->actingAs(partnersStaffWith(['partners.view']), 'staff')->postJson('/api/v1/admin/partners', partnersInput())->assertForbidden();
    forgetGuards();
    $this->actingAs(partnersStaffWith(['events.view.all']), 'staff')->getJson('/api/v1/admin/partners')->assertForbidden();
});

it('invites a partner user on create when inviteUser is sent (decision 11)', function () {
    Mail::fake();
    $staff = partnersStaffWith(['partners.manage']);

    $data = $this->actingAs($staff, 'staff')->postJson('/api/v1/admin/partners', partnersInput([
        'inviteUser' => ['name' => 'Anil', 'email' => 'Anil@Malabar.test'],
    ]))->assertCreated()->json('data');

    expect($data['invitedUser'])->toMatchArray(['email' => 'anil@malabar.test', 'status' => 'invited', 'workspace' => 'partner', 'partnerId' => $data['id'], 'roles' => ['service_partner']])
        ->and($data)->not->toHaveKey('devInviteToken');

    $user = User::query()->where('email', 'anil@malabar.test')->firstOrFail();
    expect(UserInvitation::query()->where('user_id', $user->id)->exists())->toBeTrue();
    Mail::assertSent(InvitationMail::class, fn ($m) => $m->hasTo('anil@malabar.test') && $m->partner);

    // Email already used by a login → 409 and nothing created.
    $this->postJson('/api/v1/admin/partners', partnersInput(['email' => 'other@x.test', 'inviteUser' => ['name' => 'X', 'email' => 'anil@malabar.test']]))
        ->assertStatus(409)->assertJsonPath('message', 'A user with this email already exists.');
    expect(ServicePartner::query()->count())->toBe(1);
});

// ------------------------------------------------------------------ list + detail

it('lists partners with filters and the PartnerRow shape', function () {
    $a = partnersMake(['business_name' => 'Alpha Caterers', 'city' => 'Kochi', 'rating_avg' => '4.6', 'rating_count' => 8]);
    $b = partnersMake(['business_name' => 'Beta Clicks', 'city' => 'Thrissur', 'service_areas' => [['city' => 'kochi', 'radiusKm' => 30]]], ['photography']);
    $c = partnersMake(['business_name' => 'Gamma Events', 'city' => 'Kozhikode'] + ['verification_status' => VerificationStatus::Applied, 'account_status' => AccountStatus::Pending], ['catering', 'photography']);

    $this->actingAs(partnersStaffWith(['partners.view']), 'staff');

    $rows = $this->getJson('/api/v1/admin/partners')->assertOk()->json('data');
    expect(array_column($rows, 'businessName'))->toBe(['Alpha Caterers', 'Beta Clicks', 'Gamma Events'])
        ->and($rows[0])->toMatchArray([
            'reference' => $a->reference, 'serviceCategoryIds' => ['catering'], 'coverage' => 'Kochi', 'verification' => 'verified',
            'accountStatus' => 'active', 'activeBookings' => 0, 'responseRate' => null, 'avgResponseHours' => null,
            'rating' => 4.6, 'reviewCount' => 8, 'dailyCapacity' => 1,
        ])
        ->and($rows[1]['coverage'])->toBe('Thrissur, kochi');

    $names = fn (string $q) => array_column($this->getJson('/api/v1/admin/partners?'.$q)->assertOk()->json('data'), 'businessName');

    expect($names('city=KOCHI'))->toBe(['Alpha Caterers', 'Beta Clicks'])
        ->and($names('serviceCategoryId=photography'))->toBe(['Beta Clicks', 'Gamma Events'])
        ->and($names('verification=applied,under_review'))->toBe(['Gamma Events'])
        ->and($names('accountStatus=active'))->toBe(['Alpha Caterers', 'Beta Clicks'])
        ->and($names('minRating=4'))->toBe(['Alpha Caterers'])
        ->and($names('minRating=5'))->toBe([])
        ->and($names('search='.strtolower($b->reference)))->toBe(['Beta Clicks'])
        ->and($names('search=gamma'))->toBe(['Gamma Events'])
        ->and($names('sort=businessName&dir=desc'))->toBe(['Gamma Events', 'Beta Clicks', 'Alpha Caterers']);

    $this->getJson('/api/v1/admin/partners?sort=nope')->assertUnprocessable();
    $this->getJson('/api/v1/admin/partners?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.lastPage', 3);
});

it('returns PartnerDetail with users (status as title), activity and empty later-milestone lists', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner, UserStatus::Invited);

    $staff = partnersStaffWith(['partners.view']);
    $this->actingAs($staff, 'staff')->postJson("/api/v1/admin/partners/{$partner->id}/notes", ['text' => 'Called the owner'])->assertNoContent();

    $detail = $this->getJson("/api/v1/admin/partners/{$partner->id}")->assertOk()->json('data');
    expect($detail['partner']['id'])->toBe($partner->id)
        ->and($detail['partner']['internalNotes'][0])->toMatchArray(['text' => 'Called the owner', 'authorId' => $staff->id, 'authorName' => $staff->name])
        ->and($detail['stats'])->toMatchArray(['requests' => 0, 'responseRate' => null, 'conversion' => null])
        ->and($detail['invitations'])->toBe([])
        ->and($detail['bookings'])->toBe([])
        ->and($detail['availability'])->toBe([])
        ->and($detail['users'])->toBe([['id' => $user->id, 'name' => $user->name, 'avatarColor' => $user->avatar_color, 'title' => 'invited']])
        ->and($detail['activity'][0])->toMatchArray(['entityType' => 'partner', 'entityId' => $partner->id, 'title' => 'Internal note added', 'detail' => 'Called the owner', 'actorKind' => 'staff', 'internal' => true]);

    $this->getJson('/api/v1/admin/partners/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    $this->postJson("/api/v1/admin/partners/{$partner->id}/notes", ['text' => '  '])->assertUnprocessable()->assertJsonPath('message', 'Note cannot be empty.');
});

// ------------------------------------------------------------------ update

it('updates only allowed, changed keys and audits them', function () {
    $partner = partnersMake(['email' => 'old@x.test']);
    $staff = partnersStaffWith(['partners.manage']);

    $data = $this->actingAs($staff, 'staff')->patchJson("/api/v1/admin/partners/{$partner->id}", [
        'businessName' => 'Renamed',
        'city' => $partner->city, // unchanged
        'verification' => 'verified', 'accountStatus' => 'suspended', 'reference' => 'X', 'source' => 'self_registration', // blocked
        'packages' => [['serviceCategoryId' => 'catering', 'name' => 'Sadya for 100', 'description' => 'Veg', 'startingPrice' => 2500000]],
        'commission' => ['model' => 'fixed_fee', 'fixedFee' => 100000], // ignored: no commission permission
    ], ['If-Unmodified-Since-Version' => '1'])->assertOk()->json('data');

    expect($data['businessName'])->toBe('Renamed')
        ->and($data['reference'])->toBe($partner->reference)
        ->and($data['accountStatus'])->toBe('active')
        ->and($data['packages'][0])->toMatchArray(['name' => 'Sadya for 100', 'startingPrice' => 2500000])
        ->and($data)->not->toHaveKey('commission')
        ->and($data['version'])->toBe(2);

    $audit = AuditLog::query()->where('action', 'partner.updated')->firstOrFail();
    expect(array_keys($audit->after))->toEqualCanonicalizing(['businessName', 'packages']);
    expect(DB::table('activity_entries')->where('subject_id', $partner->id)->value('detail'))->toBe('businessName, packages');

    // Stale version → 409; duplicate email → 409.
    $this->patchJson("/api/v1/admin/partners/{$partner->id}", ['city' => 'Kollam'], ['If-Unmodified-Since-Version' => '1'])->assertStatus(409);
    partnersMake(['email' => 'taken@x.test']);
    $this->patchJson("/api/v1/admin/partners/{$partner->id}", ['email' => 'Taken@x.test'])->assertStatus(409)->assertJsonPath('errors.email', ['Duplicate']);

    // Nothing changed → no new version, no audit.
    $this->patchJson("/api/v1/admin/partners/{$partner->id}", ['businessName' => 'Renamed'])->assertOk()->assertJsonPath('data.version', 2);
    expect(AuditLog::query()->where('action', 'partner.updated')->count())->toBe(1);
});

// ------------------------------------------------------------------ documents after registration (decision 10)

it('lets staff add a verification document from a partner_document upload', function () {
    partnersFakeStorage();
    $partner = partnersMake();
    $staff = partnersStaffWith(['partners.manage']);
    $this->actingAs($staff, 'staff');

    $attachmentId = $this->post('/api/v1/admin/uploads', ['file' => partnersPdf(), 'purpose' => 'partner_document'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $doc = $this->postJson("/api/v1/admin/partners/{$partner->id}/documents", ['type' => 'gst', 'attachmentId' => $attachmentId])
        ->assertCreated()->json('data.documents.0');
    expect($doc)->toMatchArray(['type' => 'gst', 'label' => 'gst.pdf', 'status' => 'submitted'])
        ->and($doc['attachment']['id'])->toBe($attachmentId);
    expect(AuditLog::query()->where('action', 'partner.document_added')->exists())->toBeTrue();

    // The same file cannot back two documents; wrong purpose is refused.
    $this->postJson("/api/v1/admin/partners/{$partner->id}/documents", ['type' => 'pan', 'attachmentId' => $attachmentId])->assertUnprocessable();
    $other = partnersAttachment('general');
    $this->postJson("/api/v1/admin/partners/{$partner->id}/documents", ['type' => 'pan', 'attachmentId' => $other->id])->assertUnprocessable();
    $this->postJson("/api/v1/admin/partners/{$partner->id}/documents", ['type' => 'passport', 'attachmentId' => $other->id])
        ->assertUnprocessable()->assertJsonPath('errors.type', ['Choose a document type']);
});

it('adds the users.partner_id foreign key', function () {
    expect(fn () => User::query()->create([
        'name' => 'Ghost', 'email' => 'ghost@x.test', 'password' => 'secret-secret', 'status' => UserStatus::Active,
        'workspace' => Workspace::Partner, 'partner_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'avatar_color' => '#000000',
    ]))->toThrow(QueryException::class);
});

it('keeps the verification history append-only', function () {
    $partner = partnersMake();
    $row = PartnerVerification::query()->create(['partner_id' => $partner->id, 'action' => 'submitted', 'by_name' => 'x', 'at' => now()]);

    expect(fn () => $row->update(['note' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => DB::table('partner_verifications')->where('id', $row->id)->update(['note' => 'changed']))->toThrow(QueryException::class);
});
