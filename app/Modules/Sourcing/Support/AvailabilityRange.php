<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Support;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Errors;
use App\Modules\Partners\Models\PartnerAvailability;
use Illuminate\Http\Request;

/**
 * The `from`/`to` query of the availability endpoints (M2 spec § 4.2):
 * both required `yyyy-MM-dd`, `from ≤ to`, at most 400 days apart.
 */
final class AvailabilityRange
{
    public const MAX_DAYS = 400;

    /** @return array{0: string, 1: string} */
    public static function from(Request $request): array
    {
        $errors = [];
        $from = $request->query('from');
        $to = $request->query('to');
        if (! BusinessDate::isIsoDate($from)) {
            $errors['from'] = ['Use the format yyyy-MM-dd.'];
        }
        if (! BusinessDate::isIsoDate($to)) {
            $errors['to'] = ['Use the format yyyy-MM-dd.'];
        }
        if ($errors !== []) {
            throw Errors::invalid($errors);
        }
        /** @var string $from */
        /** @var string $to */
        if ($from > $to) {
            throw Errors::invalid(['to' => ['Must be on or after from']], 'The end date must be on or after the start date.');
        }
        if (BusinessDate::daysBetween($from, $to) > self::MAX_DAYS) {
            throw Errors::invalid(['to' => ['At most 400 days after from']], 'Choose a range of at most 400 days.');
        }

        return [$from, $to];
    }

    /** @return list<array<string, mixed>> console `PartnerAvailability[]` of a partner in the range, by date */
    public static function marks(string $partnerId, string $from, string $to): array
    {
        return array_values(PartnerAvailability::query()
            ->where('partner_id', $partnerId)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->orderBy('date')
            ->get()
            ->map(fn (PartnerAvailability $a): array => $a->toApi())
            ->all());
    }
}
