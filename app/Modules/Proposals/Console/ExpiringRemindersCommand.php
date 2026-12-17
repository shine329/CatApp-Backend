<?php

declare(strict_types=1);

namespace App\Modules\Proposals\Console;

use App\Modules\Events\Domain\BusinessDate;
use App\Modules\Events\Support\Outbox;
use App\Modules\Proposals\Domain\ProposalStatus;
use App\Modules\Proposals\Support\ProposalEffects;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reminds customers the day before a live proposal expires (spec § 7.5):
 * outbox `quotationExpiring`, once per proposal version (dedupe). Scheduled
 * daily at 09:00 IST.
 */
final class ExpiringRemindersCommand extends Command
{
    protected $signature = 'proposals:expiring-reminders';

    protected $description = 'Record reminders for proposals that expire tomorrow';

    public function handle(): int
    {
        $tomorrow = Carbon::now(BusinessDate::TIMEZONE)->addDay()->toDateString();
        $rows = DB::table('proposals as p')
            ->join('proposal_versions as v', function ($join): void {
                $join->on('v.proposal_id', '=', 'p.id')->on('v.version', '=', 'p.published_version');
            })
            ->join('events as e', 'e.id', '=', 'p.event_id')
            ->whereIn('p.status', ProposalStatus::liveValues())
            ->where('v.valid_until', '=', $tomorrow)
            ->whereNull('e.cancelled_at')
            ->whereNull('e.closed_at')
            ->select(['p.id', 'p.reference', 'p.event_id', 'p.published_version', 'e.customer_id'])
            ->orderBy('p.id')
            ->get();

        foreach ($rows as $r) {
            Outbox::toCustomer(
                ProposalEffects::CUSTOMER_QUOTATION_EXPIRING,
                (string) $r->customer_id,
                'Your proposal expires tomorrow',
                "{$r->reference} is valid until {$tomorrow}.",
                "/proposals/{$r->id}",
                "expiring:{$r->id}:v{$r->published_version}",
                ['proposalId' => (string) $r->id, 'eventId' => (string) $r->event_id],
            );
        }
        $this->info('Recorded '.count($rows).' reminders.');

        return self::SUCCESS;
    }
}
