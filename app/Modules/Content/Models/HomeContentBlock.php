<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Modules\Catalog\Support\LocalizedText;
use App\Modules\Content\Domain\HomeBlockKind;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A block on the customer home screen (spec § 3.1).
 *
 * @property string $id
 * @property HomeBlockKind $kind
 * @property string $title
 * @property string|null $body
 * @property string|null $image_url
 * @property string|null $link_target
 * @property bool $active
 * @property int $sort_order
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class HomeContentBlock extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'home_content_blocks';

    protected $guarded = ['id', 'version'];

    protected function casts(): array
    {
        return [
            'kind' => HomeBlockKind::class,
            'title' => LocalizedText::class,
            'body' => LocalizedText::class.':nullable',
            'active' => 'boolean',
            'sort_order' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'version' => 'integer',
        ];
    }
}
