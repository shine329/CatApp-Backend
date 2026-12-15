<?php

declare(strict_types=1);

namespace App\Modules\Partners\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Content\Domain\PublicImage;
use App\Modules\Files\Models\Attachment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\HttpError;
use App\Modules\Partners\Models\PartnerPortfolioItem;
use App\Modules\Partners\Models\ServicePartner;
use Illuminate\Support\Facades\DB;

/**
 * `POST /partner/portfolio` `{ attachmentId? | imageUrl, caption?, serviceCategoryId? }`
 * (mock `addPortfolio`, spec § 5.5). An uploaded image (purpose
 * `partner_portfolio`, visibility `shared`, uploaded by one of the partner's
 * users) is stored as the public image route `/api/v1/public/files/{id}`
 * (decision 6); otherwise an absolute `https://` URL is accepted.
 */
final class AddPortfolioItem
{
    public const MAX_ITEMS = 60;

    private const UPLOAD_PATH = '#^(?:https?://[^/]+)?/api/v1/(?:admin|partner|public)/files/([0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26})$#';

    /** @param array<string, mixed> $input */
    public function __invoke(User $actor, ServicePartner $partner, array $input): PartnerPortfolioItem
    {
        $attachmentId = $input['attachmentId'] ?? null;
        $imageUrl = is_string($input['imageUrl'] ?? null) ? trim($input['imageUrl']) : '';
        if ((! is_string($attachmentId) || $attachmentId === '') && preg_match(self::UPLOAD_PATH, $imageUrl, $m) === 1) {
            $attachmentId = strtoupper($m[1]);
        }

        if (is_string($attachmentId) && $attachmentId !== '') {
            $attachment = self::ownImage($partner, $attachmentId);
            $stored = PublicImage::route($attachment->id);
        } else {
            $attachment = null;
            if ($imageUrl === '') {
                HttpError::throw(422, 'Choose an image.', ['imageUrl' => ['Required']]);
            }
            $scheme = parse_url($imageUrl, PHP_URL_SCHEME);
            if (strlen($imageUrl) > 2048 || filter_var($imageUrl, FILTER_VALIDATE_URL) === false || $scheme !== 'https') {
                HttpError::throw(422, 'Use an uploaded image or an https:// address.', ['imageUrl' => ['Invalid']]);
            }
            $stored = $imageUrl;
        }

        $caption = $input['caption'] ?? null;
        if ($caption !== null && (! is_string($caption) || mb_strlen(trim($caption)) > 500)) {
            HttpError::throw(422, 'Use at most 500 characters.', ['caption' => ['Too long']]);
        }
        $caption = is_string($caption) && trim($caption) !== '' ? trim($caption) : null;

        $service = $input['serviceCategoryId'] ?? null;
        if ($service !== null && $service !== '') {
            if (! is_string($service) || ! DB::table('service_categories')->where('id', $service)->exists()) {
                HttpError::throw(422, 'Choose one of the services.', ['serviceCategoryId' => ['Unknown']]);
            }
        } else {
            $service = null;
        }

        return DB::transaction(function () use ($partner, $attachment, $stored, $caption, $service): PartnerPortfolioItem {
            /** @var ServicePartner $p */
            $p = ServicePartner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();
            $count = PartnerPortfolioItem::query()->where('partner_id', $p->id)->count();
            if ($count >= self::MAX_ITEMS) {
                HttpError::throw(422, 'A portfolio can hold at most '.self::MAX_ITEMS.' images. Remove one first.');
            }

            $item = PartnerPortfolioItem::query()->create([
                'partner_id' => $p->id,
                'attachment_id' => $attachment?->id,
                'image_url' => $stored,
                'caption' => $caption,
                'service_category_id' => $service,
                'sort_order' => (int) PartnerPortfolioItem::query()->where('partner_id', $p->id)->max('sort_order') + 1,
            ]);
            $p->touch();

            Audit::record('partner.portfolio_added', $p, after: ['portfolioItemId' => $item->id, 'imageUrl' => $item->image_url], entityLabel: $p->reference);

            return $item;
        });
    }

    private static function ownImage(ServicePartner $partner, string $id): Attachment
    {
        $attachment = strlen($id) === 26 ? Attachment::query()->find($id) : null;
        $ok = $attachment !== null
            && $attachment->purpose === 'partner_portfolio'
            && $attachment->visibility === 'shared'
            && $attachment->isImage()
            && $attachment->owner_type === (new User)->getMorphClass()
            && User::query()->whereKey($attachment->owner_id)->where('partner_id', $partner->id)->exists();

        if (! $ok) {
            HttpError::throw(422, 'Choose an image.', ['attachmentId' => ['Not found']]);
        }

        return $attachment;
    }
}
