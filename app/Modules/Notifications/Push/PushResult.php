<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Push;

enum PushResult
{
    case Sent;

    /** The app was removed or registered again: forget this target. */
    case Gone;

    case Failed;
}
