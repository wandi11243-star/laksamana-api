<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Services\HrisDwKoreksiService;
use App\Modules\Hris\Services\HrisDwRiwayatService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisUpahHarianService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pekerja Harian self-service (riwayat absen, upah mingguan, koreksi) and the
 * HRD queue of their corrections (#427 phase 4). The `me/*` routes need a DW
 * token; the `dw/koreksi` routes are HRD only (a DW token never reaches them,
 * BatasiAkunDw).
 */
final class HrisDwKoreksiController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisDwKoreksiService $koreksi,
        private readonly HrisDwRiwayatService $riwayat,
        private readonly HrisUpahHarianService $upah,
    ) {
        parent::__construct($access);
    }

    public function riwayat(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['nullable', 'date_format:Y-m']]);

        return $this->run(fn () => $this->riwayat->bulan(self::s($me['id'] ?? ''), $d['bulan'] ?? null));
    }

    public function upah(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['minggu' => ['nullable', 'date_format:Y-m-d']]);

        return $this->run(function () use ($me, $d) {
            $dwId = HrisDwAkun::dwIdDari(self::s($me['id'] ?? ''));
            if ($dwId === null) {
                throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
            }

            return $this->upah->upahSaya($dwId, $d['minggu'] ?? PunchRules::tglWib(PunchRules::ms()));
        });
    }

    public function ajukan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate([
            'ajuan_id' => ['required', 'string', 'max:32'],
            'jenis' => ['required', 'in:HADIR,PULANG'],
            'jam_masuk' => ['nullable', 'date_format:H:i', 'required_if:jenis,HADIR'],
            'jam_pulang' => ['nullable', 'date_format:H:i', 'required_if:jenis,PULANG'],
            'alasan' => ['required', 'string', 'max:500'],
            'foto' => ['nullable', 'string', 'max:7000000'],
        ]);

        return $this->run(fn () => $this->koreksi->ajukan(self::s($me['id'] ?? ''), self::s($me['name'] ?? ''), $d), 201);
    }

    public function saya(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->koreksi->saya(self::s($me['id'] ?? '')));
    }

    public function batal(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->koreksi->batal(self::s($me['id'] ?? ''), self::s($me['name'] ?? ''), $id));
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['status' => ['nullable', 'in:MENUNGGU,SEMUA']]);

        return $this->run(fn () => $this->koreksi->daftar($me, $d['status'] ?? 'MENUNGGU'));
    }

    public function putus(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        // Coarse gate first: a non-HRD gets 403 even with an invalid body.
        try {
            $this->koreksi->assertBoleh($me, 'Memutus koreksi absen pekerja harian');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'keputusan' => ['required', 'in:SETUJU,TOLAK'],
            'catatan' => ['nullable', 'string', 'max:500', 'required_if:keputusan,TOLAK'],
        ]);

        return $this->run(fn () => $this->koreksi->putus($me, $id, $d));
    }
}
