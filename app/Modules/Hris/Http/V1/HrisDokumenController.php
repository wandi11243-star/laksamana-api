<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDokumenService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/kelola/{karyawan/{userId}/dokumen, dokumen/{id}} (F13).
 * HR only, reads included: the archive holds identity documents, so a Kepala
 * Divisi or Pengelola Roster gets 403 here.
 */
final class HrisDokumenController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisDokumenService $dokumen,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $userId) {
            $this->lingkup->assertHr($me, 'Dokumen karyawan');

            return $this->dokumen->daftar($userId);
        });
    }

    public function store(Request $r, string $userId): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $userId) {
            $this->lingkup->assertHr($me, 'Mengunggah dokumen');

            return $this->dokumen->unggah($userId, $r->only(['kategori', 'judul', 'berlaku_sampai', 'catatan']),
                $r->file('berkas') ?? ($r->has('berkas') ? 'bukan-file' : null), self::s($me['name'] ?? ''));
        }, 201);
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($r, $me, $id) {
            $this->lingkup->assertHr($me, 'Mengubah dokumen');

            return $this->dokumen->ubah($id, $r->only(['kategori', 'judul', 'berlaku_sampai', 'catatan']),
                self::s($me['name'] ?? ''));
        });
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $id) {
            $this->lingkup->assertHr($me, 'Menghapus dokumen');
            $this->dokumen->hapus($id, self::s($me['name'] ?? ''));

            return ['id' => $id, 'dihapus' => true];
        });
    }

    public function berkas(Request $r, string $id)
    {
        $me = $this->me($r);
        try {
            $this->lingkup->assertHr($me, 'Dokumen karyawan');
            $f = $this->dokumen->berkas($id, self::s($me['name'] ?? ''));
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return response()->download($f['file'], $f['nama'], [
            'Content-Type' => $f['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
