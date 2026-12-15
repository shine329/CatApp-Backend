<?php

declare(strict_types=1);

namespace App\Modules\Partners\Models;

use App\Modules\Files\Models\Attachment;
use App\Modules\Partners\Domain\DocumentStatus;
use App\Modules\Partners\Domain\DocumentType;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $partner_id
 * @property DocumentType $type
 * @property string $label
 * @property string $attachment_id
 * @property DocumentStatus $status
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Attachment $attachment
 */
class PartnerDocument extends Model
{
    use HasUlids;

    protected $table = 'partner_documents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
        ];
    }

    /** @return BelongsTo<Attachment, $this> */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'attachment_id');
    }
}
