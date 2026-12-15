<?php

declare(strict_types=1);

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\DocumentType;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\CommissionAgreement;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerPortfolioItem;

beforeEach(function () {
    partnersSeedServices();
});

it('lists only verified, active partners with the customer-safe shape', function () {
    $shown = partnersMake([
        'business_name' => 'Zeta Caterers', 'city' => 'Kochi', 'service_areas' => [['city' => 'Aluva', 'radiusKm' => 10]],
        'description' => 'Sadya', 'years_of_experience' => 9, 'phone' => '+919999999999', 'email' => 'zeta@x.test',
        'address' => 'Secret street', 'bank_details' => 'SBI 0001', 'daily_capacity' => 7,
    ]);
    PartnerPortfolioItem::query()->create(['partner_id' => $shown->id, 'image_url' => 'https://img.test/1.jpg', 'caption' => 'Buffet']);
    PartnerPackage::query()->create(['partner_id' => $shown->id, 'service_category_id' => 'catering', 'name' => 'Basic', 'description' => '', 'starting_price' => 30000]);
    CommissionAgreement::query()->create(['partner_id' => $shown->id, 'model' => 'percentage', 'rate_bp' => 1500, 'effective_from' => '2026-01-01']);
    partnersDocument($shown, DocumentType::Gst);
    $alpha = partnersMake(['business_name' => 'Alpha Clicks'], ['photography']);
    partnersMake(['business_name' => 'Pending', 'verification_status' => VerificationStatus::UnderReview, 'account_status' => AccountStatus::Pending]);
    $suspended = partnersMake(['business_name' => 'Suspended', 'account_status' => AccountStatus::Suspended]);

    $token = customerSignIn()['token'];
    $list = $this->withToken($token)->getJson('/api/v1/app/partners')->assertOk()->json('data');

    expect(array_column($list, 'businessName'))->toBe(['Alpha Clicks', 'Zeta Caterers'])
        ->and($list[1])->toBe([
            'id' => $shown->id,
            'businessName' => 'Zeta Caterers',
            'logoUrl' => null,
            'coverImageUrl' => 'https://img.test/1.jpg',
            'serviceCategoryIds' => ['catering'],
            'locations' => ['Kochi', 'Aluva'],
            'description' => 'Sadya',
            'verification' => 'verified',
            'yearsOfExperience' => 9,
            'portfolio' => [['imageUrl' => 'https://img.test/1.jpg', 'caption' => 'Buffet']],
            'packages' => [['name' => 'Basic', 'description' => '', 'startingPrice' => 30000]],
            'reviews' => [],
            'highlights' => [],
        ])
        ->and($list[0]['coverImageUrl'])->toBe('');

    $json = json_encode($list);
    foreach (['+919999999999', 'zeta@x.test', 'Secret street', 'SBI', 'reference', 'PTN-', 'commission', 'dailyCapacity', 'documents', 'internalNotes'] as $forbidden) {
        expect($json)->not->toContain($forbidden);
    }

    $this->withToken($token)->getJson("/api/v1/app/partners/{$alpha->id}")->assertOk()->assertJsonPath('data.businessName', 'Alpha Clicks');
    $this->withToken($token)->getJson("/api/v1/app/partners/{$suspended->id}")->assertNotFound();
});

it('needs a customer token', function () {
    $this->getJson('/api/v1/app/partners')->assertUnauthorized();
});
