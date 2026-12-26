<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Push;

/** Sends one phone alert to one app installation. */
interface PushSender
{
    public function enabled(): bool;

    /**
     * @param  array<string, string>  $data
     */
    public function send(string $target, string $title, string $body, array $data, string $tag): PushResult;
}
