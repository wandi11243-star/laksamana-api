<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisDivisiService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisRekrutmenBufferService;
use App\Modules\Hris\Services\HrisRekrutmenDasborService;
use App\Modules\Hris\Services\HrisRekrutmenService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris — manpower requests from division heads and HR, with a
 * configurable recruitment approval step before a draft vacancy is created.
 */
final class HrisPermintaanController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisRekrutmenService $rekrutmen,
        private readonly HrisLingkup $lingkup,
        private readonly HrisDivisiService $divisi,
        private readonly HrisRekrutmenDasborService $dasbor,
        private readonly HrisRekrutmenBufferService $buffer,
        private readonly HrisSettingsService $settings,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        // Coarse gate first: crew get 403 even with an invalid filter.
        $me = $this->me($r);
        $uid = self::s($me['id']);
        $isApprover = $this->lingkup->isPenyetujuRekrutmen($me);
        $super = $this->access->isSuperadmin($uid);
        if (! $this->lingkup->isHr($me) && ! $super && ! $isApprover
            && ! $this->lingkup->isHead($me)) {
            throw new HrisError('forbidden', 'Permintaan tenaga untuk Kepala Divisi dan HR.', 403);
        }
        $d = $r->validate([
            'divisi' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'max:16'],
            'sebagai' => ['nullable', 'in:penyetuju'],
        ]);

        return $this->run(function () use ($me, $d, $isApprover, $super) {
            if (($d['sebagai'] ?? '') === 'penyetuju') {
                if (! $isApprover && ! $super) {
                    throw new HrisError('forbidden', 'Daftar ini khusus Penyetuju Rekrutmen.', 403);
                }

                return $this->rekrutmen->daftarPermintaan(null, 'MENUNGGU_SETUJU', true);
            }
            if ($this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id']))) {
                $div = self::s($d['divisi'] ?? '');

                return $this->rekrutmen->daftarPermintaan($div === '' ? null : [$div], $d['status'] ?? null, true);
            }
            if ($isApprover && ! $this->lingkup->isHead($me)) {
                return $this->rekrutmen->daftarPermintaan(null, 'MENUNGGU_SETUJU', true);
            }
            if ($this->lingkup->isHead($me)) {
                $div = self::s($d['divisi'] ?? '');
                $milik = $this->lingkup->headDivisi($me);
                if ($div !== '' && ! in_array($div, $milik, true)) {
                    throw new HrisError('forbidden', 'Hanya divisi sendiri.', 403);
                }

                return $this->rekrutmen->daftarPermintaan($div === '' ? $milik : [$div], $d['status'] ?? null);
            }
            throw new HrisError('forbidden', 'Permintaan tenaga untuk Kepala Divisi dan HR.', 403);
        });
    }

    /** Recruitment dashboard numbers; HR and superadmin only. */
    public function dasbor(Request $r): JsonResponse
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', 'Dasbor rekrutmen hanya untuk HR atau superadmin.', 403);
        }

        return $this->run(fn () => $this->dasbor->dasbor());
    }

    /** Candidates worth calling again, by position; HR and superadmin only. */
    public function buffer(Request $r): JsonResponse
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', 'Buffer karyawan hanya untuk HR atau superadmin.', 403);
        }

        return $this->run(fn () => $this->buffer->buffer(
            (int) $this->settings->get('rekrutmenRetensiBulan', 12),
            (array) $this->settings->get('rekrutmenTargetBuffer', []),
        ));
    }

    public function divisi(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $super = $this->access->isSuperadmin(self::s($me['id'] ?? ''));
        if (! $this->lingkup->isHr($me) && ! $super && ! $this->lingkup->isHead($me) && ! $this->lingkup->isPenyetujuRekrutmen($me)) {
            throw new HrisError('forbidden', 'Daftar Divisi hanya untuk HR, Kepala Divisi, dan Penyetuju Rekrutmen.', 403);
        }
        $milik = $this->lingkup->isHr($me) || $super || $this->lingkup->isPenyetujuRekrutmen($me)
            ? null
            : $this->lingkup->headDivisi($me);

        return $this->run(function () use ($milik) {
            $list = $this->divisi->list(false);

            return array_values(array_map(
                fn ($d) => ['id' => $d['kode'], 'nama' => $d['nama']],
                array_filter($list, fn ($d) => $milik === null || in_array($d['kode'], $milik, true)),
            ));
        });
    }

    public function store(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $super = $this->access->isSuperadmin(self::s($me['id'] ?? ''));
        if (! $this->lingkup->isHr($me) && ! $super && ! $this->lingkup->isHead($me)) {
            throw new HrisError('forbidden', 'Permintaan tenaga diajukan Kepala Divisi atau HR.', 403);
        }
        $d = $r->validate([
            'divisi' => ['nullable', 'string', 'max:64'],
            'posisi' => ['required', 'string', 'max:120'],
            'jumlah' => ['nullable', 'integer', 'min:1', 'max:100'],
            'jenis' => ['nullable', 'string', 'max:16'],
            'jenis_kerja' => ['nullable', 'in:KARYAWAN,PEKERJA_HARIAN'],
            'alasan' => ['nullable', 'string', 'max:500'],
            'dibutuhkan_tgl' => ['nullable', 'date_format:Y-m-d'],
            'kualifikasi' => ['nullable', 'string', 'max:2000'],
            'level' => ['nullable', 'in:CREW,STAFF,LEAD,MANAGER'],
            'mendesak' => ['nullable', 'boolean'],
        ]);

        return $this->run(fn () => $this->rekrutmen->bentukPermintaan(
            $this->rekrutmen->buatPermintaan($me, $d), $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id']))), 201);
    }

    public function decide(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'status' => ['required', 'string', 'max:16'],
            'nota' => ['nullable', 'string', 'max:255'],
            'jumlah_final' => ['nullable', 'integer', 'min:1', 'max:100'],
            'alasan_ubah' => ['nullable', 'string', 'max:255'],
            'biaya_per_orang' => ['nullable', 'integer', 'min:0'],
            'berubah' => ['required', 'integer', 'min:1'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $id, $d) {
            $row = $this->find($id);

            $biaya = $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id']));

            return $this->rekrutmen->bentukPermintaan(
                $this->rekrutmen->putusPermintaan($me, $row, $d), $biaya);
        });
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'posisi' => ['sometimes', 'string', 'max:120'], 'jumlah' => ['sometimes', 'integer', 'min:1', 'max:100'], 'jenis' => ['sometimes', 'in:TAMBAHAN,PENGGANTI'], 'jenis_kerja' => ['sometimes', 'in:KARYAWAN,PEKERJA_HARIAN'], 'alasan' => ['sometimes', 'string', 'max:500'], 'dibutuhkan_tgl' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'kualifikasi' => ['sometimes', 'nullable', 'string', 'max:2000'], 'biaya_per_orang' => ['sometimes', 'nullable', 'integer', 'min:0'], 'level' => ['sometimes', 'nullable', 'in:CREW,STAFF,LEAD,MANAGER'], 'mendesak' => ['sometimes', 'boolean']]);

        return $this->run(function () use ($me, $id, $d) {
            $row = $this->rekrutmen->ubahPermintaan($me, $this->find($id), $d);

            return $this->rekrutmen->bentukPermintaan($row, $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id'])));
        });
    }

    public function tunda(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'alasan' => ['required', 'string', 'max:255']]);

        return $this->run(fn () => $this->rekrutmen->bentukPermintaan(
            $this->rekrutmen->tundaPermintaan($me, $this->find($id), $d), true));
    }

    public function lanjut(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->rekrutmen->bentukPermintaan(
            $this->rekrutmen->lanjutPermintaan($me, $this->find($id), $d), true));
    }

    public function resend(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->rekrutmen->bentukPermintaan(
            $this->rekrutmen->kirimUlang($me, $this->find($id), $d),
            $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id'])),
        ));
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(function () use ($me, $id, $d) {
            $row = $this->find($id);

            return $this->rekrutmen->bentukPermintaan(
                $this->rekrutmen->batalPermintaan($me, $row, $d),
                $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id'])),
            );
        });
    }

    private function find(string $id): HrisPermintaanTenaga
    {
        $row = HrisPermintaanTenaga::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Permintaan tidak ada.', 404);
        }

        return $row;
    }
}
