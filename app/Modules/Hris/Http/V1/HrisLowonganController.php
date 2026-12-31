<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisRekrutmenService;
use App\Modules\Hris\Services\HrisSaringCepat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/hris/lowongan — vacancies, HR or superadmin only. */
final class HrisLowonganController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisRekrutmenService $rekrutmen,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    private function hrAtauSuperadmin(array $me, string $apa): void
    {
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR atau superadmin.', 403);
        }
    }

    // ---------------------------------------------------------------- vacancies

    public function lowongan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Melihat lowongan');
        $d = $r->validate(['tutup' => ['nullable', 'boolean']]);

        return $this->run(fn () => $this->rekrutmen->daftarLowongan(! empty($d['tutup'])));
    }

    public function buatLowongan(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Membuka lowongan');
        $d = $r->validate(['divisi' => ['required', 'string', 'max:64'], 'posisi' => ['required', 'string', 'max:120'], 'jumlah' => ['required', 'integer', 'min:1', 'max:100'], 'jenis' => ['nullable', 'in:TAMBAHAN,PENGGANTI'], 'jenis_kerja' => ['required', 'in:KARYAWAN,PEKERJA_HARIAN'], 'alasan' => ['nullable', 'string', 'max:500'], 'kualifikasi' => ['nullable', 'string', 'max:2000'], 'biaya_per_orang' => ['nullable', 'integer', 'min:0']]);

        return $this->run(fn () => $this->rekrutmen->bukaSendiri($me, $d), 201);
    }

    public function ubahLowongan(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Mengubah lowongan');
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'posisi' => ['sometimes', 'string', 'max:120'], 'jumlah' => ['sometimes', 'integer', 'min:1', 'max:100'], 'deskripsi' => ['sometimes', 'nullable', 'string', 'max:10000'], 'kriteria' => ['sometimes', 'nullable', 'string', 'max:2000'], 'biaya_per_orang' => ['sometimes', 'nullable', 'integer', 'min:0'], 'tutup_tgl' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'tentang_peran' => ['sometimes', 'nullable', 'string', 'max:5000'], 'tanggung_jawab' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'kualifikasi_publik' => ['sometimes', 'nullable', 'string', 'max:5000'], 'waktu_kerja' => ['sometimes', 'array', 'max:4'], 'waktu_kerja.*' => ['string', 'max:12'],
            'usia_min' => ['sometimes', 'nullable', 'integer', 'min:15', 'max:70'], 'tampil' => ['sometimes', 'in:WEBSITE,LINK'],
            'syarat_wajib' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'saring' => ['sometimes', 'nullable', 'array'],
            'saring.kata_cocok' => ['nullable', 'array', 'max:30'], 'saring.kata_cocok.*' => ['string', 'max:60'],
            'saring.kata_berkaitan' => ['nullable', 'array', 'max:30'], 'saring.kata_berkaitan.*' => ['string', 'max:60'],
            'saring.pendidikan_min' => ['nullable', 'in:'.implode(',', HrisSaringCepat::PENDIDIKAN)],
            'saring.kota' => ['nullable', 'string', 'max:60'], 'saring.wajib_domisili' => ['nullable', 'boolean']]);

        return $this->run(fn () => $this->rekrutmen->bentukLowongan($this->rekrutmen->ubahLowongan($me, $this->findLowongan($id), $d)));
    }

    public function terbitLowongan(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Menerbitkan lowongan');
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'tampil' => ['sometimes', 'in:WEBSITE,LINK']]);

        return $this->run(fn () => $this->rekrutmen->bentukLowongan($this->rekrutmen->terbitkan($me, $this->findLowongan($id), $d)));
    }

    public function duplikatLowongan(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Menduplikat lowongan');

        return $this->run(fn () => $this->rekrutmen->bentukLowongan($this->rekrutmen->duplikat($me, $this->findLowongan($id))), 201);
    }

    public function tutupLowongan(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $this->hrAtauSuperadmin($me, 'Menutup lowongan');
        $d = $r->validate(['berubah' => ['required', 'integer', 'min:1'], 'tolak_sisa' => ['sometimes', 'boolean']]);

        return $this->run(function () use ($me, $id, $d) {
            $row = HrisLowongan::query()->find($id);
            if (! $row) {
                throw new HrisError('not_found', 'Lowongan tidak ada.', 404);
            }

            return $this->rekrutmen->bentukLowongan($this->rekrutmen->tutupLowongan($me, $row, $d));
        });
    }

    private function findLowongan(string $id): HrisLowongan
    {
        $row = HrisLowongan::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Lowongan tidak ada.', 404);
        }

        return $row;
    }
}
