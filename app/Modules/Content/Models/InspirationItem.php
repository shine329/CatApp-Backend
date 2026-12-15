<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Modules\Catalog\Support\LocalizedText;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An inspiration gallery item (spec § 3.1).
 *
 * @property string $id
 * @property string $title
 * @property string $description
 * @property string $image_url
 * @property string $category
 * @property list<string> $tags
 * @property list<string> $service_category_ids
 * @property list<string> $event_category_ids
 * @property bool $published
 * @property bool $featured
 * @property int $sort_order
 * @property string $credit
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class InspirationItem extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'inspiration_items';

    protected $guarded = ['id', 'version'];

    protected function casts(): array
    {
        return [
            'title' => LocalizedText::class,
            'description' => LocalizedText::class,
            'tags' => 'array',
            'service_category_ids' => 'array',
            'event_category_ids' => 'array',
            'published' => 'boolean',
            'featured' => 'boolean',
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }
}
