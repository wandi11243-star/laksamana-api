<?php

namespace App\Support;

use RuntimeException;

/**
 * A WhatsApp send that did not succeed. `ragu` = the answer never came back
 * (timeout, proxy error), so the message MAY have gone out: never retry it
 * without a person checking the phone. Otherwise it certainly was not sent.
 */
class GowaGagal extends RuntimeException
{
    public function __construct(string $message, public readonly bool $ragu = false)
    {
        parent::__construct($message);
    }
}
