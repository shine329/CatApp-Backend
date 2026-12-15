<?php

declare(strict_types=1);

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Domain\CustomerPhone;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Duplicate detection (mock `findDuplicateRows`, M1 spec § 4.3): live
 * (non-merged) customers with the same normalised phone, the same email
 * (case-insensitive) or the same name (longer than 3 characters,
 * case-insensitive). Phone and email compare blind-index hashes.
 */
final class DuplicateCustomers
{
    public const GENERIC_PHONE_DUPLICATE = 'A customer with this phone number already exists.';

    private const LIMIT = 20;

    public function __construct(private readonly CustomerVisibility $visibility) {}

    /**
     * 409 when a live customer (other than `$exceptId`) already uses the phone.
     * Decision 8: the existing record is named only when `$actor` can see it.
     */
    public function assertPhoneFree(string $e164, User $actor, ?string $exceptId = null): void
    {
        $existing = $this->liveWithPhone($e164, $exceptId);
        if ($existing === null) {
            return;
        }

        $message = $this->visibility->canSee($existing, $actor)
            ? "{$existing->name} ({$existing->reference}) already uses this phone number."
            : self::GENERIC_PHONE_DUPLICATE;

        throw ErrorResponse::conflict($message, ['phone' => ['Duplicate']]);
    }

    public function liveWithPhone(string $e164, ?string $exceptId = null): ?Customer
    {
        return Customer::query()
            ->where('phone_hash', CustomerPhone::hash($e164))
            ->where('status', '<>', CustomerStatus::Merged->value)
            ->when($exceptId !== null, fn (Builder $q) => $q->whereKeyNot($exceptId))
            ->first();
    }

    /**
     * Possible duplicates the actor can see, executives eager-loaded.
     *
     * @param  string|null  $phone  raw or E.164; ignored unless it normalises
     * @return Collection<int, Customer>
     */
    public function visibleMatches(User $actor, ?string $name = null, ?string $email = null, ?string $phone = null, ?string $exceptId = null): Collection
    {
        $phoneE164 = $phone !== null ? CustomerPhone::normalize($phone) : null;
        $email = $email !== null ? trim($email) : '';
        $name = $name !== null ? mb_strtolower(trim($name)) : '';
        $useName = mb_strlen($name) > 3;

        if ($phoneE164 === null && $email === '' && ! $useName) {
            return new Collection;
        }

        $query = Customer::query()
            ->with('executive')
            ->where('status', '<>', CustomerStatus::Merged->value)
            ->when($exceptId !== null, fn (Builder $q) => $q->whereKeyNot($exceptId))
            ->where(function (Builder $q) use ($phoneE164, $email, $name, $useName): void {
                if ($phoneE164 !== null) {
                    $q->orWhere('phone_hash', CustomerPhone::hash($phoneE164));
                }
                if ($email !== '') {
                    $q->orWhere('email_hash', Customer::emailHash($email));
                }
                if ($useName) {
                    $q->orWhereRaw('lower(name) = ?', [$name]);
                }
            });

        return $this->visibility->scope($query, $actor)
            ->orderBy('reference')
            ->limit(self::LIMIT)
            ->get();
    }
}
