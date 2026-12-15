<?php

declare(strict_types=1);

namespace App\Shared\Http\Query;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * List query parameters shared by every paginated endpoint (console
 * API_CONTRACT.md "List query parameters"): `page`, `per_page`, `search`,
 * `sort`, `dir` (asc|desc). Arrays arrive as one comma-separated value.
 */
final class ListQuery
{
    public const MAX_PER_PAGE = 100;

    /**
     * @param  'asc'|'desc'  $dir
     */
    private function __construct(
        public readonly int $page,
        public readonly int $perPage,
        public readonly ?string $search,
        public readonly ?string $sort,
        public readonly string $dir,
        private readonly Request $request,
    ) {}

    public static function from(Request $request, int $defaultPerPage = 25): self
    {
        $page = max(1, (int) $request->query('page', '1'));
        $perPage = (int) ($request->query('per_page') ?? $request->query('perPage') ?? $defaultPerPage);
        $perPage = min(self::MAX_PER_PAGE, max(1, $perPage));
        $search = trim((string) $request->query('search', ''));
        $sort = $request->query('sort');
        $dir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        return new self($page, $perPage, $search === '' ? null : $search, is_string($sort) && $sort !== '' ? $sort : null, $dir, $request);
    }

    /** @return list<string> values of a comma-separated filter, empty when absent */
    public function list(string $name): array
    {
        $raw = $this->request->query($name);
        if (is_array($raw)) {
            $raw = implode(',', array_map('strval', $raw));
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $v) => $v !== ''));
    }

    public function string(string $name): ?string
    {
        $v = $this->request->query($name);

        return is_string($v) && $v !== '' ? $v : null;
    }

    public function bool(string $name): ?bool
    {
        $v = $this->request->query($name);
        if ($v === null || $v === '') {
            return null;
        }

        return filter_var($v, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Applies `sort`/`dir` from an allow-list (public name => column), with a
     * default. An unknown sort key is a 422, not a silent fallback.
     *
     * @param  array<string, string>  $allowed
     */
    public function applySort(Builder $query, array $allowed, string $defaultColumn, string $defaultDir = 'desc'): void
    {
        if ($this->sort === null) {
            $query->orderBy($defaultColumn, $defaultDir);
        } elseif (! array_key_exists($this->sort, $allowed)) {
            throw ValidationException::withMessages(['sort' => ['Sort by one of: '.implode(', ', array_keys($allowed)).'.']]);
        } else {
            $query->orderBy($allowed[$this->sort], $this->dir);
        }
    }

    /**
     * @return LengthAwarePaginator<int, mixed>
     */
    public function paginate(Builder $query): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, mixed> $page */
        $page = $query->paginate($this->perPage, ['*'], 'page', $this->page);

        return $page;
    }
}
