<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Domain\CustomerStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\InternalNote;
use App\Modules\Customers\Policies\CustomerVisibility;
use App\Modules\Customers\Support\ContactRedaction;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/customers/{targetId}/merge` (mock `mergeCustomers`, M1 spec § 4.3):
 *
 *   same ids → 422 "Choose two different customers."; blank reason → 422;
 *   missing or invisible → 404; either merged → 409; both app-linked → 409
 *   (decision 9).
 *
 * In one transaction: the source's events (and later bookings, payments,
 * tickets, conversations) move to the target; the source's notes are copied
 * plus a "Merged …" note; preferences are united; the target takes the source
 * email when it has none, and the app link when only the source has one; the
 * source becomes `merged`. Audit `customer.merged` on the target.
 */
final class MergeCustomers
{
    public const ALREADY_MERGED = 'One of these records was already merged.';

    public const BOTH_APP_LINKED = 'Both customers use the mobile app. Merge is not supported.';

    public function __construct(
        private readonly CustomerVisibility $visibility,
        private readonly CustomerEvents $events,
    ) {}

    public function __invoke(string $targetId, mixed $sourceId, mixed $reason, User $actor): Customer
    {
        $sourceId = is_string($sourceId) ? trim($sourceId) : '';
        $reason = is_string($reason) ? trim($reason) : '';

        if ($sourceId === '') {
            throw ErrorResponse::invalid(['sourceId' => ['Choose the customer to merge']]);
        }
        if ($sourceId === $targetId) {
            throw ErrorResponse::invalid(['sourceId' => ['Choose two different customers.']], 'Choose two different customers.');
        }
        if ($reason === '') {
            throw ErrorResponse::invalid(['reason' => ['A reason is required.']], 'A reason is required.');
        }
        if (mb_strlen($reason) > 1000) {
            throw ErrorResponse::invalid(['reason' => ['Use at most 1000 characters.']]);
        }

        // Visibility first, so an invisible record is a plain 404.
        $this->visibility->findOrFail($targetId, $actor);
        $this->visibility->findOrFail($sourceId, $actor);

        return DB::transaction(function () use ($targetId, $sourceId, $reason, $actor): Customer {
            // Lock both rows in id order so concurrent merges cannot deadlock.
            $locked = Customer::query()->whereKey([$targetId, $sourceId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $locked->get($targetId);
            $source = $locked->get($sourceId);
            if ($target === null || $source === null) {
                throw new HttpException(404, CustomerVisibility::NOT_FOUND);
            }
            if ($target->isMerged() || $source->isMerged()) {
                throw ErrorResponse::conflict(self::ALREADY_MERGED);
            }
            if ($target->isAppLinked() && $source->isAppLinked()) {
                throw ErrorResponse::conflict(self::BOTH_APP_LINKED);
            }

            $now = Carbon::now();
            $moved = $this->events->moveToCustomer($source, $target);

            // Copy the source's notes (oldest first, keeping author and time), then the merge note.
            $notes = InternalNote::query()
                ->where('subject_type', $source->getMorphClass())
                ->where('subject_id', $source->id)
                ->orderBy('created_at')->orderBy('id')
                ->get();
            foreach ($notes as $n) {
                $copy = $n->replicate();
                $copy->subject_id = $target->id;
                $copy->created_at = $n->created_at;
                $copy->save();
            }
            AddCustomerNote::write(
                $target,
                "Merged {$source->reference} ({$source->name}, ".ContactRedaction::phone($source->phone_e164).") into this record: {$reason}",
                $actor,
                $now,
            );

            $target->preferences = array_values(array_unique([...$target->preferences, ...$source->preferences]));
            if ($target->email === null && $source->email !== null) {
                $target->setEmail($source->email);
            }

            $accountId = null;
            if (! $target->isAppLinked() && $source->isAppLinked()) {
                $accountId = $source->account_id;
            }

            $source->status = CustomerStatus::Merged;
            $source->merged_into_id = $target->id;
            $source->account_id = null;
            $source->save();

            if ($accountId !== null) {
                $target->account_id = $accountId;
            }
            $target->last_interaction_at = $now;
            $target->save();

            Audit::record(
                'customer.merged',
                $target,
                before: ['source' => $source->reference],
                after: $moved + ($accountId !== null ? ['appAccountMoved' => true] : []),
                reason: $reason,
                entityLabel: $target->reference,
            );

            return $target;
        });
    }
}
