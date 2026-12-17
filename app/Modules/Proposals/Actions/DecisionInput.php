<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Proposals\Domain\DecisionChannel;
use App\Modules\Proposals\Domain\DecisionKind;

/**
 * Input of `RecordCustomerDecision` (spec § 4.6). Exactly one of
 * `$staff` (staff-recorded, channel `recorded_by_staff`) or `$account`
 * (the customer in the app, channel `mobile_app`) is set.
 */
final class DecisionInput
{
    /**
     * @param  list<string>  $lineIds
     * @param  list<string>  $optionalIds
     */
    private function __construct(
        public readonly DecisionKind $kind,
        public readonly ?string $packageId,
        public readonly array $lineIds,
        public readonly array $optionalIds,
        public readonly ?string $message,
        public readonly DecisionChannel $channel,
        public readonly ?string $channelDetail,
        public readonly ?User $staff,
        public readonly ?CustomerAccount $account,
        public readonly ?Customer $customer,
        public readonly ?string $idempotencyKey,
    ) {}

    /**
     * @param  list<string>  $lineIds
     * @param  list<string>  $optionalIds
     */
    public static function staff(DecisionKind $kind, ?string $packageId, array $lineIds, array $optionalIds, ?string $message, ?string $channelDetail, User $staff, ?string $idempotencyKey): self
    {
        return new self($kind, $packageId, $lineIds, $optionalIds, $message, DecisionChannel::RecordedByStaff, $channelDetail, $staff, null, null, $idempotencyKey);
    }

    /**
     * @param  list<string>  $lineIds
     * @param  list<string>  $optionalIds
     */
    public static function app(DecisionKind $kind, ?string $packageId, array $lineIds, array $optionalIds, ?string $message, CustomerAccount $account, Customer $customer, ?string $idempotencyKey): self
    {
        return new self($kind, $packageId, $lineIds, $optionalIds, $message, DecisionChannel::MobileApp, 'customer_app', null, $account, $customer, $idempotencyKey);
    }

    public function fromApp(): bool
    {
        return $this->channel === DecisionChannel::MobileApp;
    }
}
