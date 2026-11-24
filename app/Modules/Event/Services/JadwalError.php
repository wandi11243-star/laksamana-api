<?php

namespace App\Modules\Event\Services;

use RuntimeException;

/** A failed schedule batch / jamTalent write, carrying the v1 error envelope parts. */
class JadwalError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
