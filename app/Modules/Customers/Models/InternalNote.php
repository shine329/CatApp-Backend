<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Staff-only note on a customer or a service partner (design § 6.1).
 * `subject_type` holds the morph alias (`customer`, `service_partner`).
 * Never exposed on `/app` or `/partner`.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $text
 * @property string|null $author_id
 * @property string $author_name
 * @property Carbon $created_at
 */
class InternalNote extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'internal_notes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
