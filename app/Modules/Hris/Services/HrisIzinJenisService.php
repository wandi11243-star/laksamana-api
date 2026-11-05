<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisIzinJenis;
use App\Support\Teks;

/**
 * Izin kinds (P5): HR decides per kind whether it is paid and whether proof is
 * mandatory. Kinds are never deleted, only switched off, because approved
 * requests keep pointing at them.
 */
final class HrisIzinJenisService
{
    public function __construct(
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
    ) {}

    /** @return array<int,array<string,mixed>> */
    public function daftar(bool $semua = false): array
    {
        $q = HrisIzinJenis::query()->orderBy('urutan')->orderBy('nama');
        if (! $semua) {
            $q->where('aktif', true);
        }

        return $q->get()->map(fn (HrisIzinJenis $j) => $this->shape($j))->all();
    }

    /** @return array<string,mixed> */
    public function shape(HrisIzinJenis $j): array
    {
        return ['id' => $j->id, 'nama' => $j->nama, 'dibayar' => (bool) $j->dibayar,
            'wajib_bukti' => (bool) $j->wajib_bukti, 'aktif' => (bool) $j->aktif,
            'urutan' => (int) $j->urutan, 'berubah' => (int) $j->version];
    }

    /**
     * Create (no $id) or update one kind. HR only.
     *
     * @param  array{id:string,name:string}  $me
     */
    public function simpan(array $me, array $in, ?string $id = null): HrisIzinJenis
    {
        $this->lingkup->assertHr($me, 'Mengatur jenis izin');
        $row = $id === null ? new HrisIzinJenis : HrisIzinJenis::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Jenis izin tidak ada.', 404);
        }
        $nama = mb_substr(trim(Teks::s($in['nama'] ?? $row->nama ?? '')), 0, 120);
        if ($nama === '') {
            throw new HrisError('validation_failed', 'Nama jenis izin wajib diisi.', 422);
        }
        if (HrisIzinJenis::query()->where('nama', $nama)->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists()) {
            throw new HrisError('validation_failed', "Jenis izin \"{$nama}\" sudah ada.", 422);
        }
        $row->fill([
            'nama' => $nama,
            'dibayar' => (bool) ($in['dibayar'] ?? $row->dibayar ?? false),
            'wajib_bukti' => (bool) ($in['wajib_bukti'] ?? $row->wajib_bukti ?? true),
            'aktif' => (bool) ($in['aktif'] ?? $row->aktif ?? true),
            'urutan' => (int) ($in['urutan'] ?? $row->urutan ?? ((int) HrisIzinJenis::query()->max('urutan') + 1)),
        ])->save();
        $this->audit->record(Teks::s($me['name'] ?? ''), $id === null ? 'izin_jenis_dibuat' : 'izin_jenis_diubah',
            'hris_izin_jenis', $row->id, ['nama' => $nama, 'dibayar' => (bool) $row->dibayar,
                'wajib_bukti' => (bool) $row->wajib_bukti, 'aktif' => (bool) $row->aktif]);

        return $row->fresh();
    }

    /** The active kind a request is filed under; refuses a missing or retired one. */
    public function untukPengajuan(string $id): HrisIzinJenis
    {
        $row = $id === '' ? null : HrisIzinJenis::query()->where('id', $id)->where('aktif', true)->first();
        if (! $row) {
            throw new HrisError('validation_failed', 'Pilih jenis izin yang masih aktif.', 422);
        }

        return $row;
    }
}
