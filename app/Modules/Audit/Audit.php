<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CustomerAccount;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Middleware\AssignRequestId;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Audit helper. Call from Actions after a state change:
 *
 *   Audit::record('user.profile_updated', $user, before: [...], after: [...]);
 *
 * The actor is the signed-in user of whichever guard authenticated the request
 * (or pass one explicitly, e.g. right after a login). Request id and IP are
 * taken from the current request.
 */
final class Audit
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        string $action,
        ?Model $entity = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?Authenticatable $actor = null,
        ?string $entityLabel = null,
    ): AuditLog {
        $actor ??= self::currentActor();
        $request = app()->bound('request') ? request() : null;

        return AuditLog::query()->create([
            'actor_type' => self::actorType($actor),
            'actor_id' => $actor !== null ? (string) $actor->getAuthIdentifier() : null,
            'actor_label' => self::actorLabel($actor),
            'action' => $action,
            'entity_type' => $entity !== null ? self::entityType($entity) : null,
            'entity_id' => $entity !== null ? (string) $entity->getKey() : null,
            'entity_label' => $entityLabel,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'request_id' => AssignRequestId::current(),
        ]);
    }

    private static function currentActor(): ?Authenticatable
    {
        foreach (['staff', 'partner', 'customer'] as $guard) {
            if (Auth::guard($guard)->hasUser()) {
                return Auth::guard($guard)->user();
            }
        }

        return null;
    }

    private static function actorType(?Authenticatable $actor): string
    {
        return match (true) {
            $actor instanceof User => $actor->isPartnerUser() ? 'partner_user' : 'staff',
            $actor instanceof CustomerAccount => 'customer',
            $actor === null => 'system',
            default => class_basename($actor),
        };
    }

    private static function actorLabel(?Authenticatable $actor): ?string
    {
        return $actor instanceof User ? $actor->name.' <'.$actor->email.'>' : null;
    }

    private static function entityType(Model $entity): string
    {
        return $entity->getTable();
    }
}
