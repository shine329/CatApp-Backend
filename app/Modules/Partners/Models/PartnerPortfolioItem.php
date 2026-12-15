<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $partner_id
 * @property string|null $attachment_id
 * @property string $image_url
 * @property string|null $caption
 * @property string|null $service_category_id
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PartnerPortfolioItem extends Model
{
    use HasUlids;

    protected $table = 'partner_portfolio_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }
}
