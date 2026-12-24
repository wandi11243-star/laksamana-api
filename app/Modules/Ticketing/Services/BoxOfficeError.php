<?php

namespace App\Modules\Ticketing\Services;

use RuntimeException;

/** A refusal of the box office; the message is shown to the crew as is. */
class BoxOfficeError extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'rejected', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
