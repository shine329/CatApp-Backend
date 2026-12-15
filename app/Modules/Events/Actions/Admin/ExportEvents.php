<?php

declare(strict_types=1);

namespace App\Modules\Events\Actions\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Events\Http\Admin\EventRowPresenter;
use App\Modules\Events\Queries\EventList;
use App\Modules\Identity\Models\User;
use App\Shared\Http\Query\ListQuery;

/**
 * `GET /admin/events/export` (mock `exportEventsCsv`): the list rows (same
 * filters and visibility, every page) as CSV, without contact details.
 * Audit `events.exported` with the row count and filters.
 */
final class ExportEvents
{
    public const MAX_ROWS = 10000;

    private const HEADERS = ['Reference', 'Event', 'Type', 'Customer', 'Date', 'Location', 'Guests', 'Services', 'Budget', 'Executive', 'Status', 'Next action', 'Priority', 'Created'];

    public function __construct(private readonly EventList $list) {}

    /** @param array<string, mixed> $filters */
    public function __invoke(ListQuery $query, array $filters, User $actor): string
    {
        $lines = [self::line(self::HEADERS)];
        $count = 0;

        $this->list->query($query, $actor)
            ->with(EventRowPresenter::WITH)
            ->limit(self::MAX_ROWS)
            ->get()
            ->chunk(500)
            ->each(function ($chunk) use (&$lines, &$count): void {
                foreach (EventRowPresenter::rows($chunk) as $r) {
                    $count++;
                    /** @var list<array{name: string}> $services */
                    $services = $r['services'];
                    $lines[] = self::line([
                        $r['reference'], $r['name'], $r['categoryName'], $r['customerName'], $r['date'] ?? '', $r['location'], $r['guestCount'] ?? '',
                        implode('; ', array_map(fn (array $s): string => $s['name'], $services)),
                        $r['budgetLabel'], $r['executive']['name'] ?? '', $r['status'], $r['nextAction'] ?? '', $r['priority'],
                        substr((string) ($r['createdAt'] ?? ''), 0, 10),
                    ]);
                }
            });

        Audit::record('events.exported', null, after: ['filters' => $filters], entityLabel: "{$count} rows", actor: $actor);

        return implode("\r\n", $lines);
    }

    /**
     * RFC 4180 with formula-injection protection (console `toCsv`): text
     * starting with = + - @ tab or CR gets a leading apostrophe.
     *
     * @param  list<mixed>  $cells
     */
    public static function line(array $cells): string
    {
        return implode(',', array_map(function (mixed $v): string {
            if ($v === null) {
                return '';
            }
            $s = (string) $v;
            if (is_string($v) && preg_match('/^[=+\-@\t\r]/', $s) === 1) {
                $s = "'".$s;
            }

            return preg_match('/[",\n\r]/', $s) === 1 ? '"'.str_replace('"', '""', $s).'"' : $s;
        }, $cells));
    }
}
