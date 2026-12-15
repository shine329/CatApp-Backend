<?php

declare(strict_types=1);

namespace App\Modules\Events\Support;

use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Files\Models\Attachment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Event ↔ attachment links (`event_attachments`). Attachments keep their own
 * visibility (M0): staff see every linked file; customers see `customer` and
 * `shared` ones (spec § 6.6, § 6.8).
 *
 * @phpstan-type Link array{attachment: Attachment, addedByType: string, addedById: string|null, serviceCategoryId: string|null}
 */
final class EventAttachments
{
    public const CUSTOMER_VISIBILITIES = ['customer', 'shared'];

    public const MAX_PER_EVENT = 30;

    /**
     * @param  list<string>  $eventIds
     * @return array<string, list<Link>> event id => links, oldest first
     */
    public static function forEvents(array $eventIds, bool $customerVisibleOnly = false): array
    {
        if ($eventIds === []) {
            return [];
        }
        $rows = DB::table('event_attachments')
            ->whereIn('event_id', $eventIds)
            ->orderBy('created_at')
            ->orderBy('attachment_id')
            ->get();
        $attachments = Attachment::query()->whereIn('id', $rows->pluck('attachment_id')->all())->get()->keyBy('id');

        $out = [];
        foreach ($rows as $row) {
            $a = $attachments->get((string) $row->attachment_id);
            if ($a === null || ($customerVisibleOnly && ! in_array($a->visibility, self::CUSTOMER_VISIBILITIES, true))) {
                continue;
            }
            $out[(string) $row->event_id][] = [
                'attachment' => $a,
                'addedByType' => (string) $row->added_by_type,
                'addedById' => $row->added_by_id !== null ? (string) $row->added_by_id : null,
                'serviceCategoryId' => $row->service_category_id !== null ? (string) $row->service_category_id : null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<Link>  $links
     * @return list<array<string, mixed>>
     */
    public static function present(array $links, string $surface): array
    {
        $out = [];
        foreach ($links as $l) {
            $data = (new AttachmentResource($l['attachment'], $surface))->resolve();
            if ($surface === 'app') {
                $data['serviceCategoryId'] = $l['serviceCategoryId'];
            }
            $out[] = $data;
        }

        return $out;
    }

    public static function isLinked(string $eventId, string $attachmentId): bool
    {
        return DB::table('event_attachments')->where('event_id', $eventId)->where('attachment_id', $attachmentId)->exists();
    }

    public static function count(string $eventId): int
    {
        return DB::table('event_attachments')->where('event_id', $eventId)->count();
    }

    public static function link(string $eventId, string $attachmentId, string $addedByType, ?string $addedById, ?string $serviceCategoryId = null): void
    {
        DB::table('event_attachments')->insertOrIgnore([
            'event_id' => $eventId,
            'attachment_id' => $attachmentId,
            'added_by_type' => $addedByType,
            'added_by_id' => $addedById,
            'service_category_id' => $serviceCategoryId,
            'created_at' => Carbon::now(),
        ]);
    }
}
