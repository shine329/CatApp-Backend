<?php

declare(strict_types=1);

namespace App\Modules\Quotations\Console;

use App\Modules\Quotations\Actions\ExpireQuotations;
use Illuminate\Console\Command;

/**
 * `quotations:expire` (spec § 7.5): daily at 00:10 IST, scheduled by
 * QuotationsServiceProvider.
 */
final class ExpireQuotationsCommand extends Command
{
    protected $signature = 'quotations:expire';

    protected $description = 'Expire quotations whose latest version is no longer valid';

    public function handle(ExpireQuotations $expire): int
    {
        $count = $expire();
        $this->info("Expired {$count} quotations.");

        return self::SUCCESS;
    }
}
