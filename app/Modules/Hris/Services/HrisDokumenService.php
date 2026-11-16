<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDokumen;
use App\Modules\Hris\Models\HrisKaryawan;

/**
 * Personal document archive of a Karyawan (F13): KTP, KK, NPWP, ... with an
 * optional expiry date. HR only, reads included: these files hold identity
 * data. Removal is soft (dihapus_at); the file stays on the private disk.
 */
final class HrisDokumenService
{
    private const FOLDER = 'hris-dokumen';

    public function __construct(
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisAuditService $audit,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @return array<int,array<string,mixed>> */
    public function daftar(string $userId): array
    {
        $k = $this->karyawan->find($userId);
        $today = HrisKontrakService::hariIni();

        return HrisDokumen::query()->where('user_id', $k->user_id)->whereNull('dihapus_at')
            ->orderByRaw('berlaku_sampai IS NULL')->orderBy('berlaku_sampai')->orderByDesc('created_at')
            ->get()->map(fn (HrisDokumen $d) => $this->bentuk($d, $today))->all();
    }

    /** @param array<string,mixed> $in  @return array<string,mixed> */
    public function unggah(string $userId, array $in, mixed $file, string $by): array
    {
        $k = $this->karyawan->find($userId);
        $isi = $this->isi($in, true);
        if ($file === null) {
            throw new HrisError('berkas_wajib', 'Berkas dokumen wajib dilampirkan.', 422);
        }
        $b = HrisBerkas::baca($file);
        $path = HrisBerkas::simpan(self::FOLDER, $b);
        try {
            $d = HrisDokumen::query()->create($isi + [
                'user_id' => $k->user_id, 'berkas_path' => $path, 'berkas_nama' => $b['nama'],
                'berkas_mime' => $b['mime'], 'berkas_sha256' => $b['sha256'], 'berkas_ukuran' => $b['ukuran'],
                'diunggah_oleh' => mb_substr($by, 0, 120),
            ]);
        } catch (\Throwable $e) {
            HrisBerkas::hapus(self::FOLDER, $path);
            throw $e;
        }
        $this->audit->record($by, 'dokumen_diunggah', 'hris_dokumen', $d->id,
            ['user_id' => $k->user_id, 'kategori' => $d->kategori]);

        return $this->bentuk($d->fresh(), HrisKontrakService::hariIni());
    }

    /** @param array<string,mixed> $in  @return array<string,mixed> */
    public function ubah(string $id, array $in, string $by): array
    {
        $d = $this->cari($id);
        $isi = $this->isi($in, false);
        $d->fill($isi)->save();
        $this->audit->record($by, 'dokumen_diubah', 'hris_dokumen', $d->id,
            ['user_id' => $d->user_id, 'kolom' => array_keys($isi)]);

        return $this->bentuk($d->fresh(), HrisKontrakService::hariIni());
    }

    public function hapus(string $id, string $by): void
    {
        $d = $this->cari($id);
        $d->fill(['dihapus_at' => now(), 'dihapus_oleh' => mb_substr($by, 0, 120)])->save();
        $this->audit->record($by, 'dokumen_dihapus', 'hris_dokumen', $d->id, ['user_id' => $d->user_id]);
    }

    /** @return array{file:string,nama:string,mime:string} */
    public function berkas(string $id, string $by): array
    {
        $d = $this->cari($id);
        $f = HrisBerkas::untukUnduh(self::FOLDER, $d->berkas_path, (string) $d->berkas_nama, (string) $d->berkas_mime);
        $this->audit->record($by, 'dokumen_dibuka', 'hris_dokumen', $d->id, ['user_id' => $d->user_id]);

        return $f;
    }

    private function cari(string $id): HrisDokumen
    {
        return HrisDokumen::query()->whereNull('dihapus_at')->find($id)
            ?? throw new HrisError('not_found', 'Dokumen tidak ada.', 404);
    }

    /**
     * Validated columns; on update only the keys present are returned.
     *
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    private function isi(array $in, bool $baru): array
    {
        $out = [];
        if ($baru || array_key_exists('kategori', $in)) {
            $kat = strtoupper(self::s($in['kategori'] ?? ''));
            if (! in_array($kat, HrisDokumen::KATEGORI, true)) {
                throw new HrisError('validation_failed', 'Kategori harus KTP, KK, NPWP, BPJS, IJAZAH, SERTIFIKAT atau LAINNYA.', 422);
            }
            $out['kategori'] = $kat;
        }
        if ($baru || array_key_exists('judul', $in)) {
            $judul = self::s($in['judul'] ?? '');
            if ($judul === '') {
                throw new HrisError('validation_failed', 'Judul dokumen wajib diisi.', 422);
            }
            if (mb_strlen($judul) > 120) {
                throw new HrisError('validation_failed', 'Judul dokumen maksimal 120 karakter.', 422);
            }
            $out['judul'] = $judul;
        }
        if (array_key_exists('berlaku_sampai', $in)) {
            $v = self::s($in['berlaku_sampai']);
            $t = PunchRules::tglValid($v);
            if ($v !== '' && $t === '') {
                throw new HrisError('validation_failed', 'Tanggal berlaku sampai harus YYYY-MM-DD.', 422);
            }
            $out['berlaku_sampai'] = $t ?: null;
        }
        if (array_key_exists('catatan', $in)) {
            $out['catatan'] = mb_substr(self::s($in['catatan']), 0, 1000) ?: null;
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function bentuk(HrisDokumen $d, string $today): array
    {
        $sampai = $d->berlaku_sampai?->format('Y-m-d');

        return ['id' => $d->id, 'user_id' => $d->user_id, 'kategori' => $d->kategori, 'judul' => $d->judul,
            'berlaku_sampai' => $sampai,
            'sisa_hari' => $sampai !== null ? (int) round((strtotime($sampai.' 12:00:00 UTC') - strtotime($today.' 12:00:00 UTC')) / 86400) : null,
            'catatan' => $d->catatan,
            'berkas' => HrisBerkas::meta($d, "/api/v1/hris/kelola/dokumen/{$d->id}/berkas"),
            'diunggah_oleh' => $d->diunggah_oleh, 'created_at' => $d->created_at?->toIso8601String()];
    }

    // -------------------------------------------------------- perhatian / saring

    /**
     * Expiring documents (<= today + PENGINGAT_HARI, expired ones included)
     * of active employees, soonest first.
     *
     * @return array<int,array{user_id:string,berlaku_sampai:string}>
     */
    public function temuan(string $today): array
    {
        $batas = date('Y-m-d', strtotime($today.' +'.HrisPerhatianService::PENGINGAT_HARI.' days'));
        $aktif = HrisKaryawan::query()->whereNull('tanggal_keluar')->pluck('user_id')->all();
        if ($aktif === []) {
            return [];
        }

        return HrisDokumen::query()->whereNull('dihapus_at')->whereIn('user_id', $aktif)
            ->whereNotNull('berlaku_sampai')->where('berlaku_sampai', '<=', $batas)
            ->orderBy('berlaku_sampai')->get(['user_id', 'berlaku_sampai'])
            ->map(fn (HrisDokumen $d) => ['user_id' => (string) $d->user_id,
                'berlaku_sampai' => $d->berlaku_sampai->format('Y-m-d')])->all();
    }

    /** @return array<int,string> user ids for saring=dokumen */
    public function idSaring(string $today): array
    {
        return array_values(array_unique(array_column($this->temuan($today), 'user_id')));
    }
}
