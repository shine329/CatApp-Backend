<?php

declare(strict_types=1);

namespace App\Shared\Models\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Integer `version` column for optimistic locking. Every saved change bumps it
 * by one; new rows start at 1.
 */
trait HasVersion
{
    public static function bootHasVersion(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('version') === null) {
                $model->setAttribute('version', 1);
            }
        });

        static::updating(function (Model $model): void {
            $model->setAttribute('version', ((int) $model->getOriginal('version')) + 1);
        });
    }
}
