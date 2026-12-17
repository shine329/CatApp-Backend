<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Partners\Domain\AccountStatus;
use App\Modules\Partners\Domain\PartnerSource;
use App\Modules\Partners\Domain\VerificationStatus;
use App\Shared\Geo\GeoPoint;
use App\Shared\Models\Concerns\HasVersion;
use Database\Factories\ServicePartnerFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A service partner business (M1 spec § 5.1). Morph alias `service_partner`.
 *
 * @property string $id
 * @property string $reference
 * @property string $business_name
 * @property string $contact_name
 * @property string $phone
 * @property string $email
 * @property string $city
 * @property string $address
 * @property list<array{city: string, radiusKm: int, placeId?: string, lat?: float, lng?: float}> $service_areas
 * @property float|null $location_lat
 * @property float|null $location_lng
 * @property string|null $location_place_id
 * @property VerificationStatus $verification_status
 * @property AccountStatus $account_status
 * @property string $description
 * @property int|null $years_of_experience
 * @property int $daily_capacity
 * @property string|null $bank_details
 * @property PartnerSource $source
 * @property string|null $relationship_manager_id
 * @property string $logo_color
 * @property string|null $rating_avg
 * @property int $rating_count
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ServicePartner extends Model
{
    /** @use HasFactory<ServicePartnerFactory> */
    use HasFactory;

    use HasUlids;
    use HasVersion;

    /** Spec § 5.1: logo colour = palette[partner count mod 8]. */
    public const LOGO_COLORS = ['#C44B58', '#E0876A', '#7C6FD6', '#2F8F83', '#B7791F', '#3B82F6', '#9D4EDD', '#2A7F19'];

    protected $table = 'service_partners';

    protected $guarded = ['id', 'version'];

    protected $hidden = ['bank_details'];

    protected function casts(): array
    {
        return [
            'service_areas' => 'array',
            'location_lat' => 'float',
            'location_lng' => 'float',
            'verification_status' => VerificationStatus::class,
            'account_status' => AccountStatus::class,
            'source' => PartnerSource::class,
            'years_of_experience' => 'integer',
            'daily_capacity' => 'integer',
            'bank_details' => 'encrypted',
            'rating_count' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function newFactory(): ServicePartnerFactory
    {
        return ServicePartnerFactory::new();
    }

    /** @return HasMany<PartnerService, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(PartnerService::class, 'partner_id')->orderBy('sort_order')->orderBy('service_category_id');
    }

    /** @return HasMany<PartnerPackage, $this> */
    public function packages(): HasMany
    {
        return $this->hasMany(PartnerPackage::class, 'partner_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<PartnerPortfolioItem, $this> */
    public function portfolio(): HasMany
    {
        return $this->hasMany(PartnerPortfolioItem::class, 'partner_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<PartnerDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(PartnerDocument::class, 'partner_id')->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<PartnerVerification, $this> */
    public function verificationHistory(): HasMany
    {
        return $this->hasMany(PartnerVerification::class, 'partner_id')->orderBy('at')->orderBy('id');
    }

    /** @return HasMany<CommissionAgreement, $this> */
    public function commissionAgreements(): HasMany
    {
        return $this->hasMany(CommissionAgreement::class, 'partner_id');
    }

    /** @return HasMany<PartnerAvailability, $this> */
    public function availability(): HasMany
    {
        return $this->hasMany(PartnerAvailability::class, 'partner_id')->orderBy('date');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'partner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function relationshipManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'relationship_manager_id');
    }

    /** The current agreement: latest `effective_from`, then latest created. */
    public function currentCommission(): ?CommissionAgreement
    {
        return $this->commissionAgreements()
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /** The business base point, when set. */
    public function locationPoint(): ?GeoPoint
    {
        return GeoPoint::of($this->location_lat, $this->location_lng);
    }

    /**
     * API `location`: `{ lat, lng, placeId? }` or null.
     *
     * @return array{lat: float, lng: float, placeId?: string}|null
     */
    public function locationApi(): ?array
    {
        if ($this->location_lat === null || $this->location_lng === null) {
            return null;
        }
        $out = ['lat' => $this->location_lat, 'lng' => $this->location_lng];
        if ($this->location_place_id !== null) {
            $out['placeId'] = $this->location_place_id;
        }

        return $out;
    }

    public function isBookable(): bool
    {
        return $this->verification_status === VerificationStatus::Verified && $this->account_status === AccountStatus::Active;
    }

    /**
     * `[city, ...service-area cities ≠ city]` (PartnerRow.coverage, app `locations`).
     *
     * @return list<string>
     */
    public function locations(): array
    {
        $cities = [$this->city];
        foreach ($this->service_areas as $area) {
            $c = $area['city'];
            if ($c !== '' && ! in_array(mb_strtolower($c), array_map('mb_strtolower', $cities), true)) {
                $cities[] = $c;
            }
        }

        return $cities;
    }
}
