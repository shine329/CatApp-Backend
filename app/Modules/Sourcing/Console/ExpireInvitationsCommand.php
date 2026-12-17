<?php

declare(strict_types=1);

namespace App\Modules\Sourcing\Console;

use App\Modules\Sourcing\Actions\ExpireOverdueInvitations;
use Illuminate\Console\Command;

/** Expires quotation requests past their deadline plus the grace period (M2 spec § 7.5, every 5 minutes). */
final class ExpireInvitationsCommand extends Command
{
    protected $signature = 'sourcing:expire-invitations';

    protected $description = 'Expire quotation requests whose deadline plus the grace period has passed';

    public function handle(ExpireOverdueInvitations $expire): int
    {
        $count = $expire();
        $this->info("Expired {$count} quotation request(s).");

        return self::SUCCESS;
    }
}
