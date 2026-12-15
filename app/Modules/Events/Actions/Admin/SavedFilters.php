<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Events\Models\SavedFilter;
use App\Modules\Events\Support\Errors;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Carbon;

/**
 * Saved list filters (mock `saveFilter` / `deleteFilter`): own filters only;
 * blank name → 422 "Name the filter."; deleting another user's filter is a
 * silent no-op. Not audited (personal UI state).
 */
final class SavedFilters
{
    public const MAX_PER_USER = 100;

    public function save(User $user, mixed $screen, mixed $name, mixed $params): SavedFilter
    {
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            throw Errors::invalid(['name' => ['Name the filter.']], 'Name the filter.');
        }
        $errors = [];
        if (mb_strlen($name) > 120) {
            $errors['name'] = ['Use at most 120 characters'];
        }
        $screen = is_string($screen) ? trim($screen) : '';
        if ($screen === '' || mb_strlen($screen) > 64) {
            $errors['screen'] = ['Choose the screen this filter belongs to'];
        }
        $params ??= [];
        $clean = [];
        if (! is_array($params) || ($params !== [] && array_is_list($params)) || count($params) > 50) {
            $errors['params'] = ['Send up to 50 filter values as an object'];
        } else {
            foreach ($params as $k => $v) {
                if (! is_string($k) || mb_strlen($k) > 64 || ! (is_string($v) || is_int($v) || is_bool($v)) || mb_strlen((string) $v) > 500) {
                    $errors['params'] = ['Filter values must be short text'];

                    break;
                }
                $clean[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
            }
        }
        if (SavedFilter::query()->where('user_id', $user->id)->count() >= self::MAX_PER_USER) {
            $errors['name'] = ['You already have '.self::MAX_PER_USER.' saved filters. Delete one first.'];
        }
        if ($errors !== []) {
            throw Errors::invalid($errors);
        }

        $filter = new SavedFilter;
        $filter->user_id = $user->id;
        $filter->screen = $screen;
        $filter->name = $name;
        $filter->params = $clean;
        $filter->created_at = Carbon::now();
        $filter->save();

        return $filter;
    }

    public function delete(User $user, string $id): void
    {
        SavedFilter::query()->whereKey($id)->where('user_id', $user->id)->delete();
    }
}
