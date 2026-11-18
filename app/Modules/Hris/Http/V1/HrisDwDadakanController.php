<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDwDadakanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/dw/dadakan — HRD validates the punches of a Pekerja Harian who
 * punched with no assignment (#427 phase 3). HRD only; a DW token never gets
 * here (BatasiAkunDw).
 */
final class HrisDwDadakanController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisDwDadakanService $dadakan)
    {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate([
            'status' => ['nullable', 'in:MENUNGGU,SEMUA'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->run(fn () => $this->dadakan->daftar($me, $d['status'] ?? 'MENUNGGU', $d['dari'] ?? null, $d['sampai'] ?? null));
    }

    public function sahkan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        // Coarse gate first: a non-HRD gets 403 even with an invalid body.
        $this->dadakan->assertBoleh($me, 'Mengesahkan absen dadakan');
        $d = $r->validate([
            'dw_id' => ['required', 'string', 'max:32'],
            'tgl' => ['required', 'date_format:Y-m-d'],
            'ajuan_id' => ['nullable', 'string', 'max:32'],
            'divisi' => ['nullable', 'string', 'max:16', 'required_without:ajuan_id'],
            'posisi' => ['nullable', 'string', 'max:60', 'required_without:ajuan_id'],
            'mulai' => ['nullable', 'date_format:H:i', 'required_without:ajuan_id'],
            'selesai' => ['nullable', 'date_format:H:i', 'required_without:ajuan_id'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->run(fn () => $this->dadakan->sahkan($me, $d));
    }

    public function tolak(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->dadakan->assertBoleh($me, 'Menolak absen dadakan');
        $d = $r->validate([
            'dw_id' => ['required', 'string', 'max:32'],
            'tgl' => ['required', 'date_format:Y-m-d'],
            'catatan' => ['required', 'string', 'max:255'],
        ]);

        return $this->run(fn () => $this->dadakan->tolak($me, $d['dw_id'], $d['tgl'], $d['catatan']));
    }
}
