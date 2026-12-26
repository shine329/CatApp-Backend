<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Push;

use Illuminate\Foundation\Bus\Dispatchable;

/** Delivers one customer notification to their phones after the response, so no queue worker is needed. */
final class DeliverPush
{
    use Dispatchable;

    public function __construct(public readonly string $outboxId) {}

    public function handle(CustomerPush $push): void
    {
        $push->deliver($this->outboxId);
    }
}
