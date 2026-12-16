<?php

declare(strict_types=1);

namespace App\Modules\Bd\Models;

use App\Core\Models\CoreRecord;

/** One ticket about the system (complaint / change request) of Task Management. */
final class BdTiket extends CoreRecord
{
    /** Kanban columns, in order. */
    public const STATUS = ['Baru', 'Diproses', 'Selesai', 'Ditolak'];

    protected $table = 'bd_tiket';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['files' => 'array'];
    }
}
