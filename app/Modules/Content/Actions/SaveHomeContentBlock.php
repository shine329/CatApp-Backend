<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Actions\CatalogInput;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Content\Domain\HomeBlockKind;
use App\Modules\Content\Domain\PublicImage;
use App\Modules\Content\Models\HomeContentBlock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/content/home` and `PUT …/{id}` (spec § 3.3, mock
 * `saveHomeContent`): title required, kind from the list, end date not before
 * the start date. Audit content.home_saved `{active}`.
 */
final class SaveHomeContentBlock
{
    /**
     * @param  array<string, mixed>  $input  validated request (camelCase keys)
     */
    public function __invoke(?string $id, array $input, ?int $expectedVersion = null): HomeContentBlock
    {
        $title = CatalogInput::text($input['title'] ?? null);
        if ($title === null) {
            throw ValidationException::withMessages(['title' => ['Title is required.']]);
        }
        $kind = HomeBlockKind::tryFrom(is_string($input['kind'] ?? null) ? $input['kind'] : '');
        if ($kind === null) {
            throw ValidationException::withMessages(['kind' => ['Choose one of: '.implode(', ', HomeBlockKind::codes()).'.']]);
        }
        $startsOn = CatalogInput::text($input['startsOn'] ?? null);
        $endsOn = CatalogInput::text($input['endsOn'] ?? null);
        if ($startsOn !== null && $endsOn !== null && $endsOn < $startsOn) {
            throw ValidationException::withMessages(['endsOn' => ['End date is before start date.']]);
        }
        $image = PublicImage::normalize(CatalogInput::text($input['imageUrl'] ?? null), 'imageUrl');

        return DB::transaction(function () use ($id, $input, $title, $kind, $startsOn, $endsOn, $image, $expectedVersion): HomeContentBlock {
            if ($id !== null) {
                $block = HomeContentBlock::query()->lockForUpdate()->find($id);
                if ($block === null) {
                    throw new HttpException(404, 'Block not found.');
                }
                ExpectedVersion::assert($expectedVersion, $block->version);
            } else {
                $block = new HomeContentBlock;
            }

            $keep = CatalogInput::keeper($input, $block);
            $block->fill([
                'kind' => $kind,
                'title' => $title,
                'body' => CatalogInput::text($input['body'] ?? null),
                'image_url' => $image === '' ? null : $image,
                'link_target' => CatalogInput::text($input['linkTarget'] ?? null),
                'active' => $keep('active', 'active', true),
                'sort_order' => $keep('sortOrder', 'sort_order', 0),
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
            ])->save();

            Audit::record('content.home_saved', $block, after: ['active' => $block->active], entityLabel: $block->title);

            return $block;
        });
    }
}
