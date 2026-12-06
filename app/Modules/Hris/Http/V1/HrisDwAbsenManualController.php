<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDwAbsenManualService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/dw/absen-manual — HRD enters a Pekerja Harian's attendance by
 * hand (photo + times + reason) and reads the per-person history.
 */
final class HrisDwAbsenManualController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisDwAbsenManualService $manual)
    {
        parent::__construct($access);
    }

    public function catat(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->manual->assertBoleh($me, 'Menambah absen manual');
        $d = $r->validate([
            'dw_id' => ['required', 'string', 'max:32'],
            'tgl' => ['required', 'date_format:Y-m-d'],
            'ajuan_id' => ['nullable', 'string', 'max:32'],
            'divisi' => ['nullable', 'string', 'max:16', 'required_without:ajuan_id'],
            'posisi' => ['nullable', 'string', 'max:60', 'required_without:ajuan_id'],
            'mulai' => ['nullable', 'date_format:H:i', 'required_without:ajuan_id'],
            'selesai' => ['nullable', 'date_format:H:i', 'required_without:ajuan_id'],
            'jam_masuk' => ['required', 'date_format:H:i'],
            'jam_pulang' => ['nullable', 'date_format:H:i'],
            'foto_masuk' => ['required', 'string'],
            'foto_pulang' => ['nullable', 'string', 'required_with:jam_pulang'],
            'alasan' => ['required', 'string', 'max:255'],
        ]);

        return $this->run(fn () => $this->manual->catat($me, $d));
    }

    public function riwayat(Request $r, string $dwId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->manual->riwayat($me, $dwId));
    }
}
