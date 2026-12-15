<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Partners\Actions\AddPartnerNote;
use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Partners\Models\PartnerPortfolioItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    partnersSeedServices();
    partnersFakeStorage();
});

it('shows the own profile without internal notes but with the commission', function () {
    $partner = partnersMake(['bank_details' => 'HDFC 1234']);
    CommissionAgreement::query()->create(['partner_id' => $partner->id, 'model' => 'percentage', 'rate_bp' => 1000, 'effective_from' => '2026-01-01']);
    app(AddPartnerNote::class)(staffUser(), $partner, 'Secret staff note');
    $user = partnersUserFor($partner);

    $data = $this->actingAs($user, 'partner')->getJson('/api/v1/partner/profile')->assertOk()->json('data');
    expect($data['id'])->toBe($partner->id)
        ->and($data['internalNotes'])->toBe([])
        ->and($data['commission'])->toBe(['model' => 'percentage', 'rate' => 1000, 'effectiveFrom' => '2026-01-01'])
        ->and($data['bankDetailsOnFile'])->toBeTrue()
        ->and(json_encode($data))->not->toContain('HDFC')
        ->and(json_encode($data))->not->toContain('Secret staff note');
});

it('updates only the allowed own-profile keys', function () {
    $partner = partnersMake(['business_name' => 'Original', 'city' => 'Kochi']);
    $user = partnersUserFor($partner);
    $this->actingAs($user, 'partner');

    $data = $this->patchJson('/api/v1/partner/profile', [
        'description' => 'Now with drones',
        'dailyCapacity' => 4,
        'serviceAreas' => [['city' => 'Alappuzha', 'radiusKm' => 20]],
        'services' => [['serviceCategoryId' => 'catering'], ['serviceCategoryId' => 'photography', 'startingPrice' => 1500000]],
        'businessName' => 'Hacked', 'city' => 'Delhi', 'verification' => 'verified', 'accountStatus' => 'active', 'commission' => ['model' => 'fixed_fee', 'fixedFee' => 1],
        'relationshipManagerId' => staffUser()->id,
    ], ['If-Unmodified-Since-Version' => (string) $partner->version])->assertOk()->json('data');

    expect($data['businessName'])->toBe('Original')
        ->and($data['city'])->toBe('Kochi')
        ->and($data['description'])->toBe('Now with drones')
        ->and($data['dailyCapacity'])->toBe(4)
        ->and(array_column($data['services'], 'serviceCategoryId'))->toBe(['catering', 'photography'])
        ->and($data)->not->toHaveKey('commission')
        ->and($data)->not->toHaveKey('relationshipManagerId');

    $audit = AuditLog::query()->where('action', 'partner.profile_updated')->firstOrFail();
    expect(array_keys($audit->after))->toEqualCanonicalizing(['serviceAreas', 'description', 'dailyCapacity', 'services'])
        ->and($audit->actor_type)->toBe('partner_user');
    $activity = DB::table('activity_entries')->where('subject_id', $partner->id)->first();
    expect($activity->title)->toBe('Partner updated their profile')
        ->and($activity->actor_kind)->toBe('partner')
        ->and($activity->actor_name)->toBe('Original');

    $this->patchJson('/api/v1/partner/profile', ['dailyCapacity' => 0])->assertUnprocessable()->assertJsonPath('message', 'Daily capacity must be 1–50.');
    $this->patchJson('/api/v1/partner/profile', ['dailyCapacity' => 51])->assertUnprocessable()->assertJsonPath('message', 'Daily capacity must be 1–50.');
    $this->patchJson('/api/v1/partner/profile', ['services' => []])->assertUnprocessable()->assertJsonPath('errors.services', ['Choose at least one service']);
    $this->patchJson('/api/v1/partner/profile', ['phone' => 'abc'])->assertUnprocessable()->assertJsonPath('errors.phone', ['Enter a 10-digit mobile number']);
    $this->patchJson('/api/v1/partner/profile', ['description' => 'x'], ['If-Unmodified-Since-Version' => '1'])->assertStatus(409);
});

it('adds and removes portfolio items, scoped to the partner', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner);
    $this->actingAs($user, 'partner');

    $this->postJson('/api/v1/partner/portfolio', ['caption' => 'x'])->assertUnprocessable()->assertJsonPath('message', 'Choose an image.');

    $upload = $this->post('/api/v1/partner/uploads', ['file' => UploadedFile::fake()->image('stage.jpg'), 'purpose' => 'partner_portfolio'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');
    $this->postJson('/api/v1/partner/portfolio', ['attachmentId' => $upload['id'], 'caption' => 'Stage', 'serviceCategoryId' => 'catering'])->assertNoContent();
    $this->postJson('/api/v1/partner/portfolio', ['imageUrl' => $upload['url']])->assertNoContent(); // console sends the upload URL
    $this->postJson('/api/v1/partner/portfolio', ['imageUrl' => 'https://images.example.com/a.jpg'])->assertNoContent();
    $this->postJson('/api/v1/partner/portfolio', ['imageUrl' => 'http://insecure.example.com/a.jpg'])->assertUnprocessable();

    $portfolio = $this->getJson('/api/v1/partner/profile')->json('data.portfolio');
    expect($portfolio)->toHaveCount(3)
        ->and($portfolio[0]['imageUrl'])->toEndWith('/api/v1/public/files/'.$upload['id'])
        ->and($portfolio[0]['caption'])->toBe('Stage')
        ->and($portfolio[2]['imageUrl'])->toBe('https://images.example.com/a.jpg');

    // Another partner's upload or item is out of reach.
    $other = partnersMake(['email' => 'other@x.test']);
    $otherUser = partnersUserFor($other);
    $foreign = partnersAttachment('partner_portfolio', $otherUser, 'shared', 'image/jpeg', 'x.jpg');
    $this->postJson('/api/v1/partner/portfolio', ['attachmentId' => $foreign->id])->assertUnprocessable();
    $foreignItem = PartnerPortfolioItem::query()->create(['partner_id' => $other->id, 'image_url' => 'https://x.test/a.jpg']);
    $this->deleteJson("/api/v1/partner/portfolio/{$foreignItem->id}")->assertNotFound();

    $this->deleteJson('/api/v1/partner/portfolio/'.$portfolio[0]['id'])->assertNoContent();
    expect(PartnerPortfolioItem::query()->where('partner_id', $partner->id)->count())->toBe(2);
});

it('lets the partner add a verification document it uploaded (decision 10)', function () {
    $partner = partnersMake();
    $user = partnersUserFor($partner);
    $this->actingAs($user, 'partner');

    $id = $this->post('/api/v1/partner/uploads', ['file' => partnersPdf('fssai.pdf'), 'purpose' => 'partner_document'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $data = $this->postJson('/api/v1/partner/documents', ['type' => 'fssai', 'label' => 'FSSAI licence', 'attachmentId' => $id])->assertCreated()->json('data');
    expect($data['documents'][0])->toMatchArray(['type' => 'fssai', 'label' => 'FSSAI licence', 'status' => 'submitted'])
        ->and($data['documents'][0]['attachment']['url'])->toBe("/api/v1/partner/files/{$id}");

    // Someone else's file is refused.
    $staffFile = partnersAttachment('partner_document', staffUser());
    $this->postJson('/api/v1/partner/documents', ['type' => 'gst', 'attachmentId' => $staffFile->id])->assertUnprocessable();
});

it('keeps staff out of the partner workspace and partners out of admin partner routes', function () {
    $this->actingAs(staffUser(), 'partner')->getJson('/api/v1/partner/profile')->assertForbidden();
    forgetGuards();
    $this->actingAs(partnerUser(), 'partner')->getJson('/api/v1/admin/partners')->assertUnauthorized();
});
