<?php

declare(strict_types=1);

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Domain\CustomerEvents;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\InternalNote;
use App\Modules\Customers\Support\ErrorResponse;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `POST /admin/customers/{id}/notes` (mock `addCustomerNote`): blank → 422
 * "Note cannot be empty."; stores the note, touches `last_interaction_at`
 * (without bumping the record version: a note is not an edit of the record)
 * and writes the internal activity entry "Internal note added".
 */
final class AddCustomerNote
{
    public const MAX_LENGTH = 5000;

    public function __construct(private readonly CustomerEvents $events) {}

    public function __invoke(Customer $customer, mixed $text, User $actor): InternalNote
    {
        $text = is_string($text) ? trim($text) : '';
        if ($text === '') {
            throw ErrorResponse::invalid(['text' => ['Note cannot be empty.']], 'Note cannot be empty.');
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw ErrorResponse::invalid(['text' => ['Use at most '.self::MAX_LENGTH.' characters.']]);
        }

        return DB::transaction(function () use ($customer, $text, $actor): InternalNote {
            $now = Carbon::now();
            $note = self::write($customer, $text, $actor, $now);

            Customer::query()->whereKey($customer->id)->update(['last_interaction_at' => $now]);
            $this->events->recordCustomerActivity($customer, 'Internal note added', $text, $actor);

            return $note;
        });
    }

    public static function write(Customer $customer, string $text, ?User $author, ?Carbon $at = null, ?string $authorName = null): InternalNote
    {
        $note = new InternalNote;
        $note->subject_type = $customer->getMorphClass();
        $note->subject_id = $customer->id;
        $note->text = $text;
        $note->author_id = $author?->id;
        $note->author_name = $authorName ?? $author->name ?? 'CatApp system';
        $note->created_at = $at ?? Carbon::now();
        $note->save();

        return $note;
    }
}
