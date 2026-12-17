<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Console;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Proposals\Actions\ExpireProposal;
use App\Modules\Proposals\Domain\ProposalStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Expires live proposals whose published version ended before today (end of
 * the IST day; spec § 7.5). Scheduled daily at 00:01 IST.
 */
final class ExpireProposalsCommand extends Command
{
    protected $signature = 'proposals:expire';

    protected $description = 'Expire published proposals past their validity';

    public function handle(ExpireProposal $expire): int
    {
        $today = BusinessDate::today();
        $ids = DB::table('proposals as p')
            ->join('proposal_versions as v', function ($join): void {
                $join->on('v.proposal_id', '=', 'p.id')->on('v.version', '=', 'p.published_version');
            })
            ->whereIn('p.status', ProposalStatus::liveValues())
            ->where('v.valid_until', '<', $today)
            ->orderBy('p.id')
            ->pluck('p.id');

        $count = 0;
        foreach ($ids as $id) {
            if ($expire->ifDue((string) $id, $today)) {
                $count++;
            }
        }
        $this->info("Expired {$count} proposals.");

        return self::SUCCESS;
    }
}
