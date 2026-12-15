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
 * An event type (wedding, birthday…). Slug-keyed (spec § 2.1).
 *
 * @property string $id
 * @property string $name
 * @property string $description
 * @property string $cover_image_url
 * @property string $icon_key
 * @property int $sort_order
 * @property bool $active
 * @property bool $is_custom
 * @property string|null $questions_schema_key
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ServiceCategory> $recommendedServices
 */
class EventCategory extends Model
{
    use HasVersion;

    protected $table = 'event_categories';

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
            'is_custom' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * Ordered `recommendedServiceIds`.
     *
     * @return BelongsToMany<ServiceCategory, $this>
     */
    public function recommendedServices(): BelongsToMany
    {
        return $this->belongsToMany(ServiceCategory::class, 'event_category_services', 'event_category_id', 'service_category_id')
            ->withPivot('sort_order')
            ->orderBy('event_category_services.sort_order');
    }

    /** @return list<string> */
    public function recommendedServiceIds(): array
    {
        return array_values($this->recommendedServices->map(fn (ServiceCategory $s): string => $s->id)->all());
    }
}
