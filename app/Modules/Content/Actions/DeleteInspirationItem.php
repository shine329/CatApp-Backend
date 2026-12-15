<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `DELETE /admin/content/inspiration/{id}` (mock `deleteInspiration`): a hard
 * delete; app favourites that point to it simply disappear.
 */
final class DeleteInspirationItem
{
    public function __invoke(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $item = InspirationItem::query()->lockForUpdate()->find($id);
            if ($item === null) {
                throw new HttpException(404, 'Item not found.');
            }
            $item->delete();

            Audit::record('content.inspiration_deleted', $item, before: ['title' => $item->title, 'imageUrl' => $item->image_url], entityLabel: $item->title);
        });
    }
}
