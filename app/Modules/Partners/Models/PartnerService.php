<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A service category the partner offers. Composite key (partner_id,
 * service_category_id): rows are only inserted and deleted, never updated.
 *
 * @property string $partner_id
 * @property string $service_category_id
 * @property int|null $starting_price
 * @property string|null $description
 * @property int $sort_order
 */
class PartnerService extends Model
{
    protected $table = 'partner_services';

    protected $primaryKey = 'service_category_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starting_price' => 'integer', 'sort_order' => 'integer'];
    }
}
