<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisCvPemindai;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/hris — Kandidat and Lamaran (recruitment Phase 2). HR or
 * superadmin only; a Kepala Divisi sees fulfilment on the request instead.
 * Contacts are decrypted only in the detail responses.
 */
final class HrisLamaranController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLamaranService $lamaran,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    /** Gate first, so crew get 403 rather than a validation error. */
    private function hr(Request $r, string $apa): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR atau superadmin.', 403);
        }

        return $me;
    }

    /** Like run(), for list endpoints that carry meta. */
    private function runDaftar(callable $fn): JsonResponse
    {
        try {
            [$data, $meta] = $fn();

            return ApiResponse::ok($data, $meta);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    // ---------------------------------------------------------------- lamaran

    public function index(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat lamaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['lowongan' => ['nullable', 'string', 'max:32'], 'tahap' => ['nullable', 'string', 'max:16'],
            'halaman' => ['nullable', 'integer', 'min:1']]);

        return $this->runDaftar(fn () => $this->lamaran->daftarLamaran(self::s($d['lowongan'] ?? ''),
            self::s($d['tahap'] ?? ''), (int) ($d['halaman'] ?? 1)));
    }

    public function show(Request $r, string $id): JsonResponse
    {
        return $this->run(function () use ($r, $id) {
            $me = $this->hr($r, 'Melihat lamaran');

            return $this->detail($me, $this->findLamaran($id));
        });
    }

    /** Keeps a CV on the applicant list without a vacancy. */
    public function storeCalon(Request $r): JsonResponse
    {
        return $this->store($r, null);
    }

    public function store(Request $r, ?string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mencatat lamaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'kandidat_id' => ['nullable', 'string', 'max:32'],
            'nama' => ['nullable', 'string', 'max:120'],
            'hp' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'string', 'max:190'],
            'domisili' => ['nullable', 'string', 'max:120'],
            'sumber' => ['required', 'string', 'max:16'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'cv' => ['nullable', 'string', 'max:14500000'],
            'cv_nama' => ['nullable', 'string', 'max:180'],
            'pakai_cv_lama' => ['sometimes', 'boolean'],
            'tetap_baru' => ['sometimes', 'boolean'],
            'ke_daftar_calon' => ['sometimes', 'boolean'],
        ]);

        return $this->run(function () use ($me, $id, $d) {
            $low = $id === null ? null : HrisLowongan::query()->find($id);
            if ($id !== null && ! $low) {
                throw new HrisError('not_found', 'Lowongan tidak ada.', 404);
            }

            return $this->lamaran->detailLamaran($this->lamaran->buatLamaran($me, $low, $d));
        }, 201);
    }

    /** Reads a CV without saving it: contact guesses and fit against a vacancy's criteria. */
    public function pindai(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Memindai CV');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'cv' => ['required', 'string', 'max:14500000'],
            'cv_nama' => ['required', 'string', 'max:180'],
            'lowongan_id' => ['nullable', 'string', 'max:32'],
        ]);

        return $this->run(function () use ($d) {
            $kriteria = null;
            $posisi = null;
            if (($d['lowongan_id'] ?? '') !== '') {
                $low = HrisLowongan::query()->find($d['lowongan_id']);
                if (! $low) {
                    throw new HrisError('not_found', 'Lowongan tidak ada.', 404);
                }
                $kriteria = $low->kriteria;
                $posisi = $low->posisi;
            }

            return HrisCvPemindai::pindai($d['cv'], $d['cv_nama'], $kriteria, $posisi);
        });
    }

    public function update(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mengubah lamaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'berubah' => ['required', 'integer', 'min:1'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'cv' => ['sometimes', 'nullable', 'string', 'max:14500000'],
            'cv_nama' => ['sometimes', 'nullable', 'string', 'max:180'],
            'hapus_cv' => ['sometimes', 'boolean'],
        ]);

        return $this->run(fn () => $this->lamaran->detailLamaran(
            $this->lamaran->ubahLamaran($me, $this->findLamaran($id), $d)));
    }

    public function tahap(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mengubah tahap lamaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'berubah' => ['required', 'integer', 'min:1'],
            'tahap' => ['required', 'string', 'max:16'],
            'alasan' => ['nullable', 'string', 'max:120'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'lewat_kuota' => ['sometimes', 'boolean'],
            'lowongan_id' => ['nullable', 'string', 'max:32'],
        ]);

        return $this->run(function () use ($me, $id, $d) {
            if ($this->lingkup->isAgenAktif($me) && strtoupper(trim($d['tahap'])) !== 'BARU') {
                throw new HrisError('agen_tidak_berhak', 'Akun agen hanya bisa memasukkan calon ke Pipeline; tahap berikutnya diputuskan HR.', 403);
            }

            return $this->detail($me, $this->lamaran->pindahTahap($me, $this->findLamaran($id), $d));
        });
    }

    public function batalkan(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Membatalkan keputusan');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'alasan' => ['required', 'string', 'max:500']]);

        return $this->run(fn () => $this->lamaran->detailLamaran(
            $this->lamaran->batalkan($me, $this->findLamaran($id), $d)));
    }

    public function cv(Request $r, string $id): Response
    {
        try {
            $this->hr($r, 'Mengunduh CV');

            return $this->lamaran->unduhCv($this->findLamaran($id));
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    // ---------------------------------------------------------------- kandidat

    public function cari(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Mencari kandidat');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['q' => ['nullable', 'string', 'max:120']]);

        return $this->run(fn () => $this->lamaran->cariKandidat(self::s($d['q'] ?? '')));
    }

    public function kandidat(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat Arsip Kandidat');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'posisi' => ['nullable', 'string', 'max:120'],
            'jenis_kerja' => ['nullable', 'in:KARYAWAN,PEKERJA_HARIAN'],
            'hasil' => ['nullable', 'string', 'max:16'],
            'arsip' => ['sometimes', 'boolean'],
            'sumber' => ['nullable', 'string', 'max:16'],
            'tag' => ['nullable', 'string', 'max:64'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'halaman' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->runDaftar(fn () => $this->lamaran->daftarKandidat($d));
    }

    public function showKandidat(Request $r, string $id): JsonResponse
    {
        return $this->run(function () use ($r, $id) {
            $this->hr($r, 'Melihat kandidat');

            return $this->lamaran->detailKandidat($this->findKandidat($id));
        });
    }

    public function updateKandidat(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mengubah kandidat');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate([
            'berubah' => ['required', 'integer', 'min:1'],
            'nama' => ['sometimes', 'string', 'max:120'],
            'hp' => ['sometimes', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'string', 'max:190'],
            'domisili' => ['sometimes', 'nullable', 'string', 'max:120'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'tag' => ['sometimes', 'array', 'max:20'],
            'tag.*' => ['string', 'max:64'],
        ]);

        return $this->run(fn () => $this->lamaran->detailKandidat(
            $this->lamaran->ubahKandidat($me, $this->findKandidat($id), $d)));
    }

    public function destroyKandidat(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Menghapus kandidat');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'alasan' => ['required', 'string', 'max:500']]);

        return $this->run(function () use ($me, $id, $d) {
            $this->lamaran->hapusKandidat($me, $this->findKandidat($id), $d);

            return ['hapus' => 1];
        });
    }

    /** An agent never receives the offers, which carry salary figures. */
    private function detail(array $me, HrisLamaran $l): array
    {
        $out = $this->lamaran->detailLamaran($l);

        return $this->lingkup->isAgenAktif($me) ? ['penawaran' => []] + $out : $out;
    }

    private function findLamaran(string $id): HrisLamaran
    {
        $row = HrisLamaran::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Lamaran tidak ada.', 404);
        }

        return $row;
    }

    private function findKandidat(string $id): HrisKandidat
    {
        $row = HrisKandidat::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Kandidat tidak ada.', 404);
        }

        return $row;
    }
}
