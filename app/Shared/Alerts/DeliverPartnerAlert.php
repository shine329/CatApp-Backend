<?php

declare(strict_types=1);

namespace App\Shared\Alerts;

use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Delivers one `PartnerAlert` synchronously after the response
 * (`dispatchAfterResponse`): no queue worker needed. Runs at most once per
 * instance even if the container's terminating callbacks run again.
 */
final class DeliverPartnerAlert
{
    use Dispatchable;

    private bool $done = false;

    public function __construct(public readonly PartnerAlert $alert) {}

    public function handle(): void
    {
        if ($this->done) {
            return;
        }
        $this->done = true;
        PartnerAlerts::deliver($this->alert);
    }
}
