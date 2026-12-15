<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Domain\LeadSource;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Shared\Models\Concerns\HasVersion;
use App\Shared\Security\BlindIndex;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * CRM customer record (M1 spec § 4.1). Phone and email are encrypted; set them
 * only through `setPhone()` / `setEmail()` so the blind indexes stay in step.
 *
 * @property string $id
 * @property string $reference
 * @property string|null $account_id
 * @property string $name
 * @property string $phone_e164
 * @property string $phone_hash
 * @property string $phone_last4
 * @property string|null $email
 * @property string|null $email_hash
 * @property string $city
 * @property LeadSource $lead_source
 * @property CustomerStatus $status
 * @property string|null $assigned_executive_id
 * @property list<string> $preferences
 * @property string|null $merged_into_id
 * @property string|null $created_by_id
 * @property Carbon|null $last_interaction_at
 * @property string $language
 * @property string|null $photo_attachment_id
 * @property array<string, mixed>|null $app_notification_preferences
 * @property Carbon|null $deletion_requested_at
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $executive
 * @property-read CustomerAccount|null $account
 * @property-read Collection<int, CustomerAddress> $addresses
 * @property-read Collection<int, InternalNote> $notes
 */
class Customer extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'customers';

    protected $guarded = ['id', 'version'];

    protected $hidden = ['phone_e164', 'phone_hash', 'email', 'email_hash'];

    protected $attributes = [
        'preferences' => '[]',
        'language' => 'en',
    ];

    protected function casts(): array
    {
        return [
            'phone_e164' => 'encrypted',
            'email' => 'encrypted',
            'lead_source' => LeadSource::class,
            'status' => CustomerStatus::class,
            'preferences' => 'array',
            'app_notification_preferences' => 'array',
            'last_interaction_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public static function emailHash(string $email): string
    {
        return BlindIndex::hash('email:'.mb_strtolower(trim($email)));
    }

    public function setPhone(string $e164): void
    {
        $this->phone_e164 = $e164;
        $this->phone_hash = CustomerPhone::hash($e164);
        $this->phone_last4 = CustomerPhone::lastFour($e164);
    }

    public function setEmail(?string $email): void
    {
        $email = $email !== null ? trim($email) : null;
        if ($email === null || $email === '') {
            $this->email = null;
            $this->email_hash = null;

            return;
        }

        $this->email = $email;
        $this->email_hash = self::emailHash($email);
    }

    public function isMerged(): bool
    {
        return $this->status === CustomerStatus::Merged;
    }

    public function isAppLinked(): bool
    {
        return $this->account_id !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function executive(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_executive_id');
    }

    /** @return BelongsTo<CustomerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'account_id');
    }

    /** @return BelongsTo<Attachment, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'photo_attachment_id');
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return MorphMany<InternalNote, $this> */
    public function notes(): MorphMany
    {
        return $this->morphMany(InternalNote::class, 'subject')->orderByDesc('created_at')->orderByDesc('id');
    }
}
