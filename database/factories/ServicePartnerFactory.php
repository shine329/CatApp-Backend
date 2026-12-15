<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\PartnerSource;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Modules\Partners\Models\ServicePartner;
use App\Shared\Support\ReferenceNumbers;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data only. The default partner is verified and active, so a partner
 * user built on it can sign in.
 *
 * @extends Factory<ServicePartner>
 */
final class ServicePartnerFactory extends Factory
{
    protected $model = ServicePartner::class;

    public function definition(): array
    {
        return [
            'reference' => fn (): string => ReferenceNumbers::next('PTN'),
            'business_name' => fake()->company(),
            'contact_name' => fake()->name(),
            'phone' => '+919'.fake()->numerify('#########'),
            'email' => Str::lower(fake()->unique()->userName()).'@partner.test',
            'city' => 'Kochi',
            'address' => '',
            'service_areas' => [],
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'description' => '',
            'daily_capacity' => 1,
            'source' => PartnerSource::AdminCreated,
            'logo_color' => ServicePartner::LOGO_COLORS[0],
        ];
    }

    public function status(VerificationStatus $verification, AccountStatus $account): self
    {
        return $this->state(fn () => ['verification_status' => $verification, 'account_status' => $account]);
    }

    public function applied(): self
    {
        return $this->status(VerificationStatus::Applied, AccountStatus::Pending);
    }
}
