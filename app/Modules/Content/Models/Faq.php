<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Modules\Catalog\Support\LocalizedText;
use App\Shared\Models\Concerns\HasVersion;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A support FAQ shown in the customer app (spec § 3.1, decision 7).
 *
 * @property string $id
 * @property string $question
 * @property string $answer
 * @property string $topic
 * @property int $sort_order
 * @property bool $published
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Faq extends Model
{
    use HasUlids;
    use HasVersion;

    protected $table = 'faqs';

    protected $guarded = ['id', 'version'];

    protected function casts(): array
    {
        return [
            'question' => LocalizedText::class,
            'answer' => LocalizedText::class,
            'sort_order' => 'integer',
            'published' => 'boolean',
            'version' => 'integer',
        ];
    }
}
