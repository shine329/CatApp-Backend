<?php

declare(strict_types=1);

namespace App\Modules\Identity\Sms;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** The SMS provider was unreachable or refused the message: 503, safe to retry. */
final class SmsNotSent extends HttpException
{
    public function __construct()
    {
        parent::__construct(503, 'We could not send the SMS right now. Try again in a minute.', null, ['Retry-After' => '30']);
    }
}
