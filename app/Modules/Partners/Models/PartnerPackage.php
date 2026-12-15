<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $partner_id
 * @property string $service_category_id
 * @property string $name
 * @property string $description
 * @property int|null $starting_price
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerPackage extends Model
{
    use HasUlids;

    protected $table = 'partner_packages';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starting_price' => 'integer', 'sort_order' => 'integer'];
    }
}
