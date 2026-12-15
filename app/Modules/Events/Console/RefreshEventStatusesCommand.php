<?php

declare(strict_types=1);

namespace App\Modules\Events\Console;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Support\EventStatusRefresher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Daily recompute of derived statuses (spec § 6.2): statuses that depend on
 * today's date (`eventPreparation` 7 days ahead, `inProgress` on the day)
 * change without any write. Scheduled at 00:05 IST by EventsServiceProvider.
 */
final class RefreshEventStatusesCommand extends Command
{
    protected $signature = 'events:refresh-statuses';

    protected $description = 'Recompute the derived status of every open, submitted event';

    public function handle(EventStatusRefresher $refresher): int
    {
        $today = BusinessDate::today();
        $count = 0;

        Event::query()
            ->where('is_draft', false)
            ->whereNull('cancelled_at')
            ->whereNull('closed_at')
            ->orderBy('id')
            ->chunkById(500, function (Collection $events) use ($refresher, $today, &$count): void {
                foreach ($events as $event) {
                    $refresher->refresh($event, $today);
                    $count++;
                }
            });

        $this->info("Refreshed {$count} events.");

        return self::SUCCESS;
    }
}
