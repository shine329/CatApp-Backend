<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use App\Modules\Partners\Domain\AvailabilityKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A blocked, partial or capacity-override date (spec § 5.1). Endpoints arrive
 * with M2; the M1 eligibility preview reads the table.
 *
 * @property string $id
 * @property string $partner_id
 * @property Carbon $date
 * @property AvailabilityKind $kind
 * @property string|null $note
 * @property int|null $capacity
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerAvailability extends Model
{
    use HasUlids;

    protected $table = 'partner_availability';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'kind' => AvailabilityKind::class,
            'capacity' => 'integer',
        ];
    }

    /**
     * Console `PartnerAvailability`.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return array_filter([
            'id' => $this->id,
            'partnerId' => $this->partner_id,
            'date' => $this->date->toDateString(),
            'kind' => $this->kind->value,
            'note' => $this->note,
            'capacity' => $this->capacity,
        ], fn ($v) => $v !== null);
    }
}
