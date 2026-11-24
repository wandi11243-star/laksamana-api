<?php

namespace App\Modules\Kompas\Services;

use RuntimeException;

/** The Kelola Akses document changed since the client read it; $current is the stored one. */
class CashierAksesConflict extends RuntimeException
{
    /** @param array{value:object,version:string} $current */
    public function __construct(public readonly array $current)
    {
        parent::__construct('stale');
    }
}
