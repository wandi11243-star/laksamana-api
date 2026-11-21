<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * A personal link from HR to one Kandidat (recruitment Phase 4). The raw
 * token is shown once at creation; only its SHA-256 is stored.
 * Single use, revocable, no expiry (owner decision).
 */
final class HrisKarirUndangan extends CoreRecord
{
    protected $table = 'hris_karir_undangan';

    protected $guarded = [];
}
