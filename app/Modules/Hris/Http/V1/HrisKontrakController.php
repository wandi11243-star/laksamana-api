<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Http\V1\Concerns\GerbangKelola;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisKontrakService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/kelola/{karyawan/{userId}/kontrak, kontrak/{id}} and
 * /hris/me/kontrak (F13). Kelola reads and writes are HR only (contract
 * files carry pay, notes are HR's); crew read only their own non-cancelled rows.
 * Every rule lives in HrisKontrakService.
 */
final class HrisKontrakController extends HrisBaseController
{
    use GerbangKelola;

    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisKontrakService $kontrak,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        try {
            $this->assertHr($me);
            $hasil = $this->kontrak->riwayat($userId, true);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return ApiResponse::ok($hasil['data'], $hasil['meta']);
    }

    public function store(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $userId) {
            $this->assertHr($me);

            return $this->kontrak->buat($userId, $r->only(['jenis', 'mulai', 'akhir', 'catatan', 'gaji_baru']),
                $r->file('berkas') ?? $this->berkasBukanFile($r), self::by($me));
        }, 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $id) {
            $this->assertHr($me);

            return $this->kontrak->ubah($id, $r->only(['mulai', 'akhir', 'catatan']),
                $r->file('berkas') ?? $this->berkasBukanFile($r), self::by($me));
        });
    }

    public function batal(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $id) {
            $this->assertHr($me);

            return $this->kontrak->batal($id, $r->input('alasan'), self::by($me));
        });
    }

    public function berkas(Request $r, string $id)
    {
        $me = $this->me($r);
        try {
            $this->assertHr($me);
            $row = $this->kontrak->cari($id);
            $f = $this->kontrak->berkas($row);
            $this->kontrak->auditBuka(self::by($me), $row);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return $this->unduh($f);
    }

    // ------------------------------------------------------------------ me

    public function saya(Request $r): JsonResponse
    {
        $me = $this->me($r);

        try {
            $hasil = $this->kontrak->riwayatSaya($me);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return ApiResponse::ok($hasil['data'], $hasil['meta']);
    }

    public function berkasSaya(Request $r, string $id)
    {
        $me = $this->me($r);
        try {
            $f = $this->kontrak->berkasSaya($me, $id);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return $this->unduh($f);
    }

    /** @param array{file:string,nama:string,mime:string} $f */
    private function unduh(array $f)
    {
        return response()->download($f['file'], $f['nama'], [
            'Content-Type' => $f['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A `berkas` field that is present but not a file is refused by the service. */
    private function assertHr(array $me): void
    {
        if (! $this->lingkup->isHr($me)) {
            throw new HrisError('forbidden', 'Kontrak karyawan hanya untuk HR.', 403);
        }
    }

    private function berkasBukanFile(Request $r): ?string
    {
        return $r->has('berkas') ? (string) json_encode($r->input('berkas')) : null;
    }
}
