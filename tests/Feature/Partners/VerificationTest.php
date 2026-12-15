<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Actions\ApplyVerificationAction;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\DocumentType;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    partnersSeedServices();
});

function partnersVerifier(): User
{
    return partnersStaffWith(['partners.view', 'partners.verify']);
}

function partnersAct(ServicePartner $partner, string $action, ?string $note = null)
{
    return test()->postJson("/api/v1/admin/partners/{$partner->id}/verification", array_filter(['action' => $action, 'note' => $note]));
}

it('runs every verification transition and refuses the invalid ones with 409', function (string $from, string $account, string $action, ?string $note, int $status, ?string $verification, ?string $accountAfter, ?string $message) {
    $partner = partnersMake(['verification_status' => VerificationStatus::from($from), 'account_status' => AccountStatus::from($account)]);
    foreach ([DocumentType::Gst, DocumentType::IdProof, DocumentType::Bank] as $t) {
        partnersDocument($partner, $t);
    }
    $this->actingAs(partnersVerifier(), 'staff');

    $res = partnersAct($partner, $action, $note)->assertStatus($status);
    if ($status === 200) {
        $res->assertJsonPath('data.verification', $verification)->assertJsonPath('data.accountStatus', $accountAfter);
        expect(AuditLog::query()->where('action', "partner.{$action}")->exists())->toBeTrue();
    } else {
        $res->assertJsonPath('message', $message);
    }
})->with([
    'review from applied' => ['applied', 'pending', 'review_started', null, 200, 'under_review', 'pending', null],
    'review from info_requested' => ['info_requested', 'pending', 'review_started', null, 200, 'under_review', 'pending', null],
    'review twice' => ['under_review', 'pending', 'review_started', null, 409, null, null, 'Review can start only on new applications.'],
    'info requested' => ['under_review', 'pending', 'info_requested', 'Send GST', 200, 'info_requested', 'pending', null],
    'info on verified' => ['verified', 'active', 'info_requested', 'x', 409, null, null, 'This partner is already verified.'],
    'approve' => ['under_review', 'pending', 'approved', null, 200, 'verified', 'active', null],
    'approve verified' => ['verified', 'active', 'approved', null, 409, null, null, 'This application is not open for approval.'],
    'approve rejected' => ['rejected', 'suspended', 'approved', null, 409, null, null, 'This application is not open for approval.'],
    'reject' => ['applied', 'pending', 'rejected', 'Incomplete', 200, 'rejected', 'suspended', null],
    'suspend' => ['verified', 'active', 'suspended', 'Complaints', 200, 'verified', 'suspended', null],
    'suspend twice' => ['verified', 'suspended', 'suspended', 'x', 409, null, null, 'Already suspended.'],
    'reactivate' => ['verified', 'suspended', 'reactivated', null, 200, 'verified', 'active', null],
    'reactivate rejected' => ['rejected', 'suspended', 'reactivated', null, 409, null, null, 'Only suspended, verified partners can be reactivated.'],
    'reactivate active' => ['verified', 'active', 'reactivated', null, 409, null, null, 'Only suspended, verified partners can be reactivated.'],
]);

it('requires a note for info_requested, rejected and suspended, and a known action', function (string $action) {
    $partner = partnersMake(['verification_status' => VerificationStatus::UnderReview, 'account_status' => AccountStatus::Pending]);
    $this->actingAs(partnersVerifier(), 'staff');
    partnersAct($partner, $action, '  ')->assertUnprocessable()->assertJsonPath('message', 'A note is required.');
})->with(['info_requested', 'rejected', 'suspended']);

it('refuses unknown actions and callers without partners.verify', function () {
    $partner = partnersMake();
    $this->actingAs(partnersVerifier(), 'staff');
    partnersAct($partner, 'submitted')->assertUnprocessable();
    partnersAct($partner, 'nuke')->assertUnprocessable();

    forgetGuards();
    $this->actingAs(partnersStaffWith(['partners.view', 'partners.manage']), 'staff');
    partnersAct($partner, 'suspended', 'x')->assertForbidden();
});

it('blocks approval with missing required documents unless a note is given', function () {
    $partner = partnersMake(['verification_status' => VerificationStatus::UnderReview, 'account_status' => AccountStatus::Pending]);
    partnersDocument($partner, DocumentType::Gst);
    partnersDocument($partner, DocumentType::Bank, DocumentStatus::Rejected);
    $this->actingAs(partnersVerifier(), 'staff');

    partnersAct($partner, 'approved')->assertStatus(409)
        ->assertJsonPath('message', 'Missing required documents: id_proof, bank. Add a note to approve anyway.');

    $data = partnersAct($partner, 'approved', 'Verified offline')->assertOk()->json('data');
    $statuses = array_column($data['documents'], 'status', 'type');
    expect($statuses)->toBe(['gst' => 'accepted', 'bank' => 'rejected']);
});

it('activates invited partner users on approval and notifies them', function () {
    $partner = partnersMake(['verification_status' => VerificationStatus::Applied, 'account_status' => AccountStatus::Pending]);
    $applicant = partnersUserFor($partner, UserStatus::Invited);
    $verifier = partnersVerifier();
    $this->actingAs($verifier, 'staff');

    partnersAct($partner, 'approved', 'ok')->assertOk();

    expect($applicant->refresh()->status)->toBe(UserStatus::Active);
    $outbox = collect(partnersOutbox())->firstWhere('recipient_id', $applicant->id);
    expect($outbox->title)->toBe('Your CatApp partner account is approved')
        ->and($outbox->link)->toBe('/partner')
        ->and($outbox->dedupe_key)->toBe("verification:{$partner->id}:1");

    expect(DB::table('activity_entries')->where('subject_id', $partner->id)->value('title'))->toBe('Verification: approved');
    expect($partner->verificationHistory()->get()->last()->by_name)->toBe($verifier->name);

    // The applicant can now sign in.
    forgetGuards();
    partnersSignIn($applicant);
});

it('revokes the sessions of a suspended or rejected partner and blocks the next request', function (string $action) {
    $partner = partnersMake();
    $user = partnersUserFor($partner);

    // The partner user signs in and works.
    partnersSignIn($user);
    $this->getJson('/api/v1/partner/profile')->assertOk();
    $generation = $user->refresh()->session_generation;

    // Session rows as the database driver keeps them (production driver).
    DB::table('sessions')->insert(['id' => 'sess-partner', 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => time()]);
    DB::table('sessions')->insert(['id' => 'sess-other', 'user_id' => partnerUser()->id, 'payload' => 'x', 'last_activity' => time()]);

    // Staff act from their own browser (called directly so the partner's test
    // session stays untouched); with the database driver the rows go too.
    $verifier = partnersVerifier();
    forgetGuards();
    config(['session.driver' => 'database']);
    app(ApplyVerificationAction::class)($verifier, $partner, $action, 'Fraud report');
    config(['session.driver' => 'array']);
    expect(DB::table('sessions')->where('id', 'sess-partner')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'sess-other')->exists())->toBeTrue()
        ->and($user->refresh()->session_generation)->toBe($generation + 1);

    forgetGuards();
    $this->getJson('/api/v1/partner/profile')->assertUnauthorized()->assertJsonPath('message', 'Your session has ended. Sign in again.');

    // And signing in again is refused with the partner message.
    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'correct-horse-battery'])
        ->assertForbidden()
        ->assertJsonPath('message', 'This partner account is suspended. Contact CatApp partner relations.');
})->with(['suspended', 'rejected']);

it('ends a partner session when the partner stops being active, even without revocation', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner);
    partnersSignIn($user);
    $this->getJson('/api/v1/auth/me')->assertOk();

    ServicePartner::query()->whereKey($partner->id)->update(['account_status' => 'suspended']);
    forgetGuards();

    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('reviews documents with the console messages and notifies on rejection', function () {
    $partner = partnersMake();
    $partnerUser = partnersUserFor($partner);
    $doc = partnersDocument($partner, DocumentType::Gst);
    $this->actingAs(partnersVerifier(), 'staff');
    $url = "/api/v1/admin/partners/{$partner->id}/documents/{$doc->id}/review";

    $this->postJson($url, ['status' => 'maybe'])->assertUnprocessable()->assertJsonPath('message', 'Choose accept or reject.')->assertJsonPath('errors.status', ['Invalid']);
    $this->postJson($url, ['status' => 'rejected'])->assertUnprocessable()
        ->assertJsonPath('message', 'Tell the partner why the document was rejected.')->assertJsonPath('errors.note', ['Required']);
    $this->postJson("/api/v1/admin/partners/{$partner->id}/documents/01JZZZZZZZZZZZZZZZZZZZZZZZ/review", ['status' => 'accepted'])
        ->assertNotFound()->assertJsonPath('message', 'Document not found.');

    $this->postJson($url, ['status' => 'rejected', 'note' => 'Blurred scan'])->assertOk()
        ->assertJsonPath('data.documents.0.status', 'rejected')
        ->assertJsonPath('data.documents.0.note', 'Blurred scan');
    $notice = collect(partnersOutbox())->firstWhere('recipient_id', $partnerUser->id);
    expect($notice->title)->toBe('Document rejected: GST certificate')->and($notice->body)->toBe('Blurred scan')->and($notice->link)->toBe('/partner/profile');

    $this->postJson($url, ['status' => 'accepted', 'note' => ''])->assertOk()
        ->assertJsonPath('data.documents.0.status', 'accepted')
        ->assertJsonMissingPath('data.documents.0.note');

    expect(AuditLog::query()->where('action', 'partner.document_rejected')->value('after'))->toEqual(['document' => 'GST certificate', 'status' => 'rejected'])
        ->and(AuditLog::query()->where('action', 'partner.document_accepted')->exists())->toBeTrue();
});
