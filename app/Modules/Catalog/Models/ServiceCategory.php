<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Support\LocalizedText;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A service customers can request (catering, photography…). Slug-keyed.
 * Its requirements form is the latest published `form_schemas` row of
 * `form_schema_key`.
 *
 * @property string $id
 * @property string $name
 * @property string $description
 * @property string $icon_key
 * @property string $image_url
 * @property string|null $parent_id
 * @property string $form_schema_key
 * @property int $sort_order
 * @property bool $active
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, EventCategory> $eventCategories
 */
class ServiceCategory extends Model
{
    use HasVersion;

    protected $table = 'service_categories';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = ['version'];

    protected function casts(): array
    {
        return [
            'name' => LocalizedText::class,
            'description' => LocalizedText::class,
            'sort_order' => 'integer',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * Event types this service applies to (`eventCategoryIds`).
     *
     * @return BelongsToMany<EventCategory, $this>
     */
    public function eventCategories(): BelongsToMany
    {
        return $this->belongsToMany(EventCategory::class, 'service_category_event_categories', 'service_category_id', 'event_category_id')
            ->orderBy('event_categories.sort_order')
            ->orderBy('event_categories.id');
    }

    /** @return list<string> */
    public function eventCategoryIds(): array
    {
        return array_values($this->eventCategories->map(fn (EventCategory $e): string => $e->id)->all());
    }
}
