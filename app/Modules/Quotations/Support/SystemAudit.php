<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Support;

use App\Modules\Audit\Models\AuditLog;
use App\Shared\Http\Middleware\AssignRequestId;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit rows whose actor is the system (spec § 7.1: `quotation.superseded`,
 * `quotation.expired`), even when they run inside another user's request
 * (supersede runs inside the customer's acceptance). `Audit::record` always
 * takes the signed-in user, so these are written directly with the same shape.
 */
final class SystemAudit
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(string $action, Model $entity, ?string $entityLabel = null, ?array $before = null, ?array $after = null, ?string $reason = null): void
    {
        $request = app()->bound('request') ? request() : null;

        AuditLog::query()->create([
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_label' => null,
            'action' => $action,
            'entity_type' => $entity->getTable(),
            'entity_id' => (string) $entity->getKey(),
            'entity_label' => $entityLabel,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'request_id' => AssignRequestId::current(),
        ]);
    }
}
