<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Public;

use App\Modules\Catalog\Support\CacheableJson;
use App\Modules\Content\Http\Admin\HomeContentBlockResource;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Signed-out content for the customer app (spec § 3.2). Not paginated
 * (`per_page` is ignored). Responses carry `Cache-Control: public,
 * max-age=300` and an `ETag` (304 on `If-None-Match`).
 */
final class PublicContentController
{
    /** `GET /public/content/home` — active blocks within their date window (IST), by sort order. */
    public function home(Request $request): Response
    {
        $today = Carbon::now('Asia/Kolkata')->toDateString();

        $rows = HomeContentBlock::query()
            ->where('active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->get();

        $data = $rows->map(fn (HomeContentBlock $b): array => (new HomeContentBlockResource($b, withVersion: false))->toArray($request))->all();

        return CacheableJson::respond($request, CacheableJson::encode($data));
    }

    /** `GET /public/content/inspiration` — published, featured first, then sort order, newest first. */
    public function inspiration(Request $request): Response
    {
        $rows = InspirationItem::query()
            ->where('published', true)
            ->orderByDesc('featured')
            ->orderBy('sort_order')
            ->orderByDesc('created_at')
            ->get();

        $data = $rows->map(fn (InspirationItem $i): array => (new InspirationPublicResource($i))->toArray($request))->all();

        return CacheableJson::respond($request, CacheableJson::encode($data));
    }

    /** `GET /public/support/faqs` — published, by topic then sort order. */
    public function faqs(Request $request): Response
    {
        $rows = Faq::query()
            ->where('published', true)
            ->orderBy('topic')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->get();

        $data = $rows->map(fn (Faq $f): array => (new FaqPublicResource($f))->toArray($request))->all();

        return CacheableJson::respond($request, CacheableJson::encode($data));
    }
}
