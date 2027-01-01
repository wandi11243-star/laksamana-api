<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Recruitment: manpower requests with a configurable approval step and
 * vacancies. Kandidat and Lamaran live in HrisLamaranService (Phase 2).
 */
final class HrisRekrutmenService
{
    public function __construct(
        private readonly HrisLingkup $lingkup,
        private readonly OfficeAccess $access,
        private readonly HrisAuditService $audit,
        private readonly HrisSettingsService $settings,
        private readonly HrisDivisiService $divisi,
        private readonly HrisLamaranService $lamaran,
        private readonly AccountRepository $users,
    ) {}

    /** @var array<string,?string> */
    private array $namaPemohon = [];

    /** Requester name for the detail panel; null when the account is gone. */
    private function namaPemohon(string $id): ?string
    {
        if (! array_key_exists($id, $this->namaPemohon)) {
            try {
                $u = $id === '' ? null : $this->users->userById($id);
                $this->namaPemohon[$id] = $u ? (string) ($u['name'] ?? '') : null;
            } catch (\Throwable) {
                $this->namaPemohon[$id] = null;
            }
        }

        return $this->namaPemohon[$id];
    }

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function ya(mixed $v): bool
    {
        return filter_var($v, FILTER_VALIDATE_BOOL);
    }

    private function assertHrAtauSuperadmin(array $me, string $apa): void
    {
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HR atau superadmin.', 403);
        }
    }

    // ---------------------------------------------------------------- requests

    /** @param  array{id:string,name:string}  $me */
    public function buatPermintaan(array $me, array $in): HrisPermintaanTenaga
    {
        $uid = self::s($me['id'] ?? '');
        $divisi = self::s($in['divisi'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin($uid)) {
            $milik = $this->lingkup->headDivisi($me);
            if ($divisi === '' && count($milik) === 1) {
                $divisi = $milik[0];
            }
            if (! $this->lingkup->isHead($me) || ! in_array($divisi, $milik, true)) {
                throw new HrisError('forbidden', 'Pilih Divisi yang Anda pimpin untuk mengajukan permintaan.', 403);
            }
        }
        if ($divisi === '') {
            throw new HrisError('validation_failed', 'Permintaan butuh divisi.', 422);
        }
        $posisi = self::s($in['posisi'] ?? '');
        if ($posisi === '') {
            throw new HrisError('validation_failed', 'Posisi wajib diisi.', 422);
        }
        $jenis = strtoupper(self::s($in['jenis'] ?? 'TAMBAHAN'));
        if ($jenis !== 'PENGGANTI' && $jenis !== 'TAMBAHAN') {
            throw new HrisError('validation_failed', 'Jenis harus PENGGANTI atau TAMBAHAN.', 422);
        }
        $tgl = self::s($in['dibutuhkan_tgl'] ?? '');
        if ($tgl !== '' && PunchRules::tglValid($tgl) === '') {
            throw new HrisError('validation_failed', 'Tanggal dibutuhkan harus YYYY-MM-DD.', 422);
        }
        $level = self::level($in['level'] ?? null);
        $row = HrisPermintaanTenaga::query()->create([
            'divisi' => mb_substr($divisi, 0, 64), 'posisi' => mb_substr($posisi, 0, 120),
            'jumlah' => max(1, min(100, (int) ($in['jumlah'] ?? 1))), 'jenis' => $jenis,
            'alasan' => mb_substr(self::s($in['alasan'] ?? ''), 0, 500),
            'dibutuhkan_tgl' => $tgl === '' ? null : $tgl,
            'kualifikasi' => mb_substr(self::s($in['kualifikasi'] ?? ''), 0, 2000) ?: null,
            'status' => 'MENUNGGU_HR', 'pemohon_id' => $uid,
            'jenis_kerja' => self::jenisKerja($in['jenis_kerja'] ?? 'KARYAWAN'),
        ] + (self::kolomLevelAda() ? ['level' => $level, 'mendesak' => self::ya($in['mendesak'] ?? false)] : []));
        $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_dibuat', 'hris_permintaan_tenaga', $row->id, []);

        return $row;
    }

    /** @param  array<int,string>|null  $divisis  null = all (HR/owner) */
    public function daftarPermintaan(?array $divisis, ?string $status, bool $bolehBiaya = false): array
    {
        $q = HrisPermintaanTenaga::query()
            ->leftJoin('hris_lowongan', 'hris_lowongan.permintaan_id', '=', 'hris_permintaan_tenaga.id')
            ->leftJoin('hris_divisi', 'hris_divisi.kode', '=', 'hris_permintaan_tenaga.divisi')
            ->select('hris_permintaan_tenaga.*', 'hris_lowongan.status as lowongan_status', 'hris_divisi.nama as divisi_nama')
            ->orderByDesc('hris_permintaan_tenaga.created_at');
        if ($divisis !== null) {
            $q->whereIn('hris_permintaan_tenaga.divisi', $divisis === [] ? ['__tidak_ada__'] : $divisis);
        }
        if (self::s($status ?? '') !== '') {
            $q->where('hris_permintaan_tenaga.status', strtoupper(self::s($status)));
        }
        $out = [];
        foreach ($q->limit(200)->get() as $r) {
            $out[] = $this->bentukPermintaan($r, $bolehBiaya);
        }

        return $out;
    }

    public function bentukPermintaan(HrisPermintaanTenaga $r, bool $bolehBiaya = false): array
    {
        $attributes = $r->getAttributes();
        $divisiNama = array_key_exists('divisi_nama', $attributes)
            ? $r->divisi_nama
            : HrisDivisi::query()->where('kode', $r->divisi)->value('nama');
        $lowonganStatus = array_key_exists('lowongan_status', $attributes)
            ? $r->lowongan_status
            : HrisLowongan::query()->where('permintaan_id', $r->id)->value('status');
        $low = HrisLowongan::query()->where('permintaan_id', $r->id)->first();
        $out = [
            'id' => $r->id, 'divisi' => $r->divisi, 'divisi_nama' => $divisiNama,
            'lowongan_status' => $lowonganStatus,
            'posisi' => $r->posisi,
            'jumlah' => (int) $r->jumlah, 'jenis' => $r->jenis, 'jenis_kerja' => $r->jenis_kerja ?: 'KARYAWAN', 'alasan' => $r->alasan,
            'dibutuhkan_tgl' => $r->dibutuhkan_tgl?->format('Y-m-d'),
            'kualifikasi' => $r->kualifikasi, 'status' => $r->status,
            'pemohon_id' => $r->pemohon_id, 'pemohon_nama' => $this->namaPemohon((string) $r->pemohon_id),
            'dibuat' => $r->created_at?->getTimestampMs(),
            'hr_oleh' => $r->hr_oleh, 'hr_at' => (int) $r->hr_at, 'hr_nota' => $r->hr_nota,
            'penyetuju_oleh' => $r->owner_oleh, 'penyetuju_at' => (int) $r->owner_at, 'penyetuju_nota' => $r->owner_nota,
            'jumlah_final' => $r->jumlah_final ? (int) $r->jumlah_final : null,
            'alasan_ubah' => $r->alasan_ubah,
            'level' => self::level($attributes['level'] ?? null),
            'mendesak' => (bool) ($attributes['mendesak'] ?? false),
            'pemenuhan' => $this->lamaran->pemenuhan($low),
            'berubah' => (int) $r->version,
        ] + $this->bentukWaktu($r, $attributes, $low);
        if ($bolehBiaya) {
            $out['biaya_per_orang'] = $r->biaya_per_orang === null ? null : (int) $r->biaya_per_orang;
        }

        return $out;
    }

    /**
     * Pause state and the three waiting times of a request. The pause columns
     * arrive with a manual SQL on the server (deploy runs no migrations), so
     * a missing column reads as "not paused" instead of an error.
     *
     * @param  array<string,mixed>  $attributes
     * @return array<string,mixed>
     */
    private function bentukWaktu(HrisPermintaanTenaga $r, array $attributes, ?HrisLowongan $low): array
    {
        $sejak = (int) ($attributes['ditunda_sejak'] ?? 0);
        $jeda = (int) ($attributes['jeda_hari'] ?? 0);
        $out = ['ditunda' => $sejak > 0, 'ditunda_sejak' => $sejak > 0 ? $sejak : null,
            'ditunda_alasan' => (string) ($attributes['ditunda_alasan'] ?? ''), 'jeda_hari' => $jeda, 'lama' => null];
        if (in_array($r->status, ['DITOLAK', 'DIBATALKAN'], true)) {
            return $out;
        }
        $now = PunchRules::ms();
        $setuju = null;
        $hrSelesai = null;
        $selesai = null;
        if ($r->status === 'DISETUJUI') {
            $setuju = (int) $r->owner_at > 0 ? (int) $r->owner_at : (int) $r->hr_at;
            if ($low) {
                ['hr_selesai' => $hrSelesai, 'mulai_selesai' => $selesai] = $this->lamaran->waktuPemenuhan($low);
            }
        }
        $jedaTotal = $jeda + ($sejak > 0 ? HrisRekrutmenWaktu::hari($sejak, $now) : 0);
        $target = HrisRekrutmenWaktu::targetUntuk(
            self::level($attributes['level'] ?? null),
            $this->settings->get('rekrutmenTargetLevel'),
            (int) $this->settings->get('rekrutmenTargetHari', HrisRekrutmenWaktu::TARGET_AWAL));
        $out['lama'] = HrisRekrutmenWaktu::lama(
            $r->created_at?->getTimestampMs() ?? $now, $setuju > 0 ? $setuju : null, $hrSelesai, $selesai, $now, $jedaTotal, $target);

        return $out;
    }

    /** Job level of a request; anything unknown reads as "no level". */
    private static function level(mixed $v): ?string
    {
        $l = strtoupper(self::s($v));

        return in_array($l, HrisRekrutmenWaktu::LEVEL, true) ? $l : null;
    }

    /** The level and urgent columns arrive with a manual SQL, like the pause columns. */
    private static function kolomLevelAda(): bool
    {
        return Schema::connection('core')->hasColumn('hris_permintaan_tenaga', 'level')
            && Schema::connection('core')->hasColumn('hris_permintaan_tenaga', 'mendesak');
    }

    private static function kolomTundaAda(): bool
    {
        return Schema::connection('core')->hasColumn('hris_permintaan_tenaga', 'ditunda_sejak')
            && Schema::connection('core')->hasColumn('hris_permintaan_tenaga', 'jeda_hari');
    }

    /** Stops the HR clock of an approved request (budget freeze, waiting for the owner, and so on). */
    public function tundaPermintaan(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        $this->assertHrAtauSuperadmin($me, 'Menunda permintaan tenaga');
        $alasan = mb_substr(self::s($in['alasan'] ?? ''), 0, 255);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Tulis alasan menunda.', 422);
        }
        if (! self::kolomTundaAda()) {
            throw new HrisError('belum_siap', 'Fitur tunda belum aktif di server: kolom database belum ditambahkan.', 503);
        }

        return DB::connection('core')->transaction(function () use ($me, $row, $in, $alasan) {
            $row = HrisPermintaanTenaga::query()->lockForUpdate()->findOrFail($row->id);
            HrisDivisiService::assertVersion($row->version, $in);
            if ($row->status !== 'DISETUJUI') {
                throw new HrisError('validation_failed', 'Hanya permintaan yang sudah disetujui yang bisa ditunda.', 422);
            }
            if ((int) $row->ditunda_sejak > 0) {
                throw new HrisError('already_decided', 'Permintaan ini sudah ditunda. Muat ulang dulu.', 409);
            }
            $low = HrisLowongan::query()->where('permintaan_id', $row->id)->first();
            if ($low && $this->lamaran->pemenuhan($low)['label'] === 'TERPENUHI') {
                throw new HrisError('validation_failed', 'Permintaan ini sudah terpenuhi.', 422);
            }
            $row->fill(['ditunda_sejak' => PunchRules::ms(), 'ditunda_alasan' => $alasan])->save();
            $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_ditunda', 'hris_permintaan_tenaga', $row->id, ['alasan' => $alasan]);

            return $row->fresh();
        });
    }

    /** Starts the HR clock again; the paused days stay out of the count. */
    public function lanjutPermintaan(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        $this->assertHrAtauSuperadmin($me, 'Melanjutkan permintaan tenaga');
        if (! self::kolomTundaAda()) {
            throw new HrisError('belum_siap', 'Fitur tunda belum aktif di server: kolom database belum ditambahkan.', 503);
        }

        return DB::connection('core')->transaction(function () use ($me, $row, $in) {
            $row = HrisPermintaanTenaga::query()->lockForUpdate()->findOrFail($row->id);
            HrisDivisiService::assertVersion($row->version, $in);
            $sejak = (int) $row->ditunda_sejak;
            if ($sejak <= 0) {
                throw new HrisError('already_decided', 'Permintaan ini tidak sedang ditunda. Muat ulang dulu.', 409);
            }
            $hari = HrisRekrutmenWaktu::hari($sejak, PunchRules::ms());
            $row->fill(['ditunda_sejak' => null, 'ditunda_alasan' => '', 'jeda_hari' => (int) $row->jeda_hari + $hari])->save();
            $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_dilanjutkan', 'hris_permintaan_tenaga', $row->id, ['hari_ditunda' => $hari]);

            return $row->fresh();
        });
    }

    private static function jenisKerja(mixed $v): string
    {
        $jenis = strtoupper(self::s($v));
        if (! in_array($jenis, ['KARYAWAN', 'PEKERJA_HARIAN'], true)) {
            throw new HrisError('validation_failed', 'Jenis kerja tidak dikenal.', 422);
        }

        return $jenis;
    }

    public function ubahPermintaan(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        HrisDivisiService::assertVersion($row->version, $in);
        $hr = $this->lingkup->isHr($me) || $this->access->isSuperadmin(self::s($me['id'] ?? ''));
        if ($hr) {
            if (in_array($row->status, ['DITOLAK', 'DIBATALKAN'], true)
                || ($row->status === 'DISETUJUI' && array_diff(array_keys($in), ['berubah', 'level', 'mendesak']) !== [])) {
                throw new HrisError('validation_failed', 'Permintaan ini sudah final.', 422);
            }
            if ($row->status === 'MENUNGGU_SETUJU' && (array_key_exists('jumlah', $in) || array_key_exists('biaya_per_orang', $in))) {
                throw new HrisError('validation_failed', 'Kembalikan permintaan ke HR sebelum mengubah jumlah atau biaya.', 422);
            }
            $nilaiLama = ['jumlah_final' => $row->jumlah_final, 'alasan_ubah' => $row->alasan_ubah, 'biaya_per_orang' => $row->biaya_per_orang,
                'level' => $row->level, 'mendesak' => $row->mendesak];
            $data = [];
            foreach (['posisi' => 120, 'alasan' => 500, 'kualifikasi' => 2000] as $key => $max) {
                if (array_key_exists($key, $in)) {
                    $data[$key] = mb_substr(self::s($in[$key]), 0, $max);
                }
            }
            if (array_key_exists('jumlah', $in)) {
                $data['jumlah'] = max(1, min(100, (int) $in['jumlah']));
            }
            if (array_key_exists('jenis', $in)) {
                $data['jenis'] = strtoupper(self::s($in['jenis']));
            }
            if (array_key_exists('dibutuhkan_tgl', $in)) {
                $data['dibutuhkan_tgl'] = $in['dibutuhkan_tgl'] ?: null;
            }
            if (array_key_exists('biaya_per_orang', $in)) {
                $data['biaya_per_orang'] = $in['biaya_per_orang'] === null ? null : max(0, (int) $in['biaya_per_orang']);
            }
            if (array_key_exists('jenis_kerja', $in)) {
                $data['jenis_kerja'] = self::jenisKerja($in['jenis_kerja']);
            }
            $data += $this->levelMendesak($in);
            if ($data === []) {
                return $row;
            }
            $row->fill($data)->save();
        } elseif ($row->pemohon_id === self::s($me['id'] ?? '') && $row->status === 'DIKEMBALIKAN') {
            $nilaiLama = ['jumlah_final' => $row->jumlah_final, 'alasan_ubah' => $row->alasan_ubah, 'biaya_per_orang' => $row->biaya_per_orang,
                'level' => $row->level, 'mendesak' => $row->mendesak];
            $data = array_intersect_key($in, array_flip(['posisi', 'jumlah', 'jenis', 'alasan', 'dibutuhkan_tgl', 'kualifikasi']));
            if (isset($data['jenis']) && ! in_array(strtoupper(self::s($data['jenis'])), ['TAMBAHAN', 'PENGGANTI'], true)) {
                throw new HrisError('validation_failed', 'Jenis harus Tambahan atau Pengganti.', 422);
            }
            if (isset($data['jenis'])) {
                $data['jenis'] = strtoupper(self::s($data['jenis']));
            }
            if (array_key_exists('jenis_kerja', $in)) {
                $data['jenis_kerja'] = self::jenisKerja($in['jenis_kerja']);
            }
            $data += $this->levelMendesak($in);
            $row->fill($data)->save();
        } else {
            throw new HrisError('forbidden', 'Permintaan hanya bisa diubah HR atau pemohonnya setelah dikembalikan.', 403);
        }
        $perubahanAudit = [];
        foreach (['jumlah_final', 'alasan_ubah', 'biaya_per_orang', 'level', 'mendesak'] as $kunci) {
            if (array_key_exists($kunci, $row->getChanges())) {
                $perubahanAudit[$kunci] = ['lama' => $nilaiLama[$kunci] ?? null, 'baru' => $row->{$kunci}];
            }
        }
        $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_diubah', 'hris_permintaan_tenaga', $row->id, $perubahanAudit);

        return $row->fresh();
    }

    /** @return array<string,mixed> level/mendesak from an edit; empty when the columns are not there yet */
    private function levelMendesak(array $in): array
    {
        if (! self::kolomLevelAda()) {
            return [];
        }
        $out = [];
        if (array_key_exists('level', $in)) {
            $out['level'] = self::level($in['level']);
        }
        if (array_key_exists('mendesak', $in)) {
            $out['mendesak'] = self::ya($in['mendesak']);
        }

        return $out;
    }

    public function kirimUlang(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        HrisDivisiService::assertVersion($row->version, $in);
        if ($row->status !== 'DIKEMBALIKAN' || ($row->pemohon_id !== self::s($me['id'] ?? '') && ! $this->lingkup->isHr($me))) {
            throw new HrisError('conflict', 'Permintaan ini tidak bisa dikirim ulang.', 409);
        }
        $row->fill(['status' => 'MENUNGGU_HR'])->save();
        $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_dikirim_ulang', 'hris_permintaan_tenaga', $row->id, []);

        return $row->fresh();
    }

    public function bukaSendiri(array $me, array $in): array
    {
        $this->assertHrAtauSuperadmin($me, 'Membuka lowongan');
        $jumlah = (int) ($in['jumlah'] ?? 0);
        if ($jumlah < 1 || $jumlah > 100) {
            throw new HrisError('validation_failed', 'Jumlah harus 1 sampai 100.', 422);
        }

        return DB::connection('core')->transaction(function () use ($me, $in, $jumlah) {
            $req = $this->buatPermintaan($me, $in + ['jumlah' => $jumlah]);
            $req->fill(['jumlah_final' => $jumlah, 'biaya_per_orang' => $in['biaya_per_orang'] ?? null])->save();
            $result = $this->putusPermintaan($me, $req->fresh(), ['status' => 'DISETUJUI', 'berubah' => (int) $req->version]);

            return ['permintaan' => $this->bentukPermintaan($result, true), 'lowongan' => $result->status === 'DISETUJUI'
                ? $this->bentukLowongan(HrisLowongan::query()->where('permintaan_id', $result->id)->firstOrFail()) : null];
        });
    }

    /** Fixed once published; BUKA refuses a different value for these. */
    private const KOLOM_DRAF = ['posisi', 'jumlah', 'biaya_per_orang', 'kriteria'];

    public function ubahLowongan(array $me, HrisLowongan $row, array $in): HrisLowongan
    {
        $this->assertHrAtauSuperadmin($me, 'Mengubah lowongan');
        HrisDivisiService::assertVersion($row->version, $in);
        if (! in_array($row->status, ['DRAF', 'BUKA'], true)) {
            throw new HrisError('validation_failed', 'Lowongan yang sudah ditutup tidak bisa diubah.', 422);
        }
        $buka = $row->status === 'BUKA';
        if ($buka) {
            foreach (self::KOLOM_DRAF as $kunci) {
                if (array_key_exists($kunci, $in) && ! $this->samaDenganRow($row, $kunci, $in[$kunci])) {
                    throw new HrisError('validation_failed', 'Posisi, jumlah, biaya, dan kriteria hanya bisa diubah selagi lowongan masih draf.', 422);
                }
            }
        }
        $biayaLama = $row->biaya_per_orang;
        $data = [];
        foreach (['posisi' => 120, 'deskripsi' => 10000, 'kriteria' => 2000] as $key => $max) {
            if (array_key_exists($key, $in) && ! ($buka && $key !== 'deskripsi')) {
                $data[$key] = mb_substr(self::s($in[$key]), 0, $max);
            }
        }
        if (array_key_exists('jumlah', $in) && ! $buka) {
            $data['jumlah'] = max(1, min(100, (int) $in['jumlah']));
        }
        if (array_key_exists('biaya_per_orang', $in) && ! $buka) {
            $data['biaya_per_orang'] = $in['biaya_per_orang'] === null ? null : max(0, (int) $in['biaya_per_orang']);
        }
        if (array_key_exists('tutup_tgl', $in)) {
            $data['tutup_tgl'] = $in['tutup_tgl'] ?: null;
        }
        foreach (['tentang_peran', 'tanggung_jawab', 'kualifikasi_publik'] as $key) {
            if (array_key_exists($key, $in)) {
                $teks = trim(self::s($in[$key]));
                $data[$key] = $teks === '' ? null : mb_substr($teks, 0, 5000);
            }
        }
        // Not public and not fixed at publishing, so HR can add one to a vacancy already open.
        if (array_key_exists('syarat_wajib', $in)) {
            $data['syarat_wajib'] = mb_substr(trim(self::s($in['syarat_wajib'])), 0, 2000) ?: null;
        }
        if (array_key_exists('saring', $in)) {
            $data['saring'] = $in['saring'] === null ? null : HrisSaringCepat::bersihkan($in['saring']);
        }
        if (array_key_exists('waktu_kerja', $in)) {
            $data['waktu_kerja'] = self::waktuKerja($in['waktu_kerja']);
        }
        if (array_key_exists('usia_min', $in)) {
            $data['usia_min'] = self::usiaMin($in['usia_min']);
        }
        if (array_key_exists('tampil', $in)) {
            $data['tampil'] = self::tampil($in['tampil']);
        }
        $row->fill($data)->save();
        $berubah = array_values(array_diff(array_keys($row->getChanges()), ['updated_at', 'version']));
        // A Lowongan published before the career website existed has no address yet; any save of it gives one.
        if ($buka && $row->slug === null) {
            $row = $this->beriAlamat($row);
            $berubah = array_merge($berubah, ['slug', 'kode_link']);
        }
        if ($buka) {
            if ($berubah !== []) {
                $this->audit->record(self::s($me['name'] ?? ''), 'lowongan_publik_diubah', 'hris_lowongan', $row->id, ['kunci' => $berubah]);
            }
        } else {
            $this->audit->record(self::s($me['name'] ?? ''), 'lowongan_draf_diubah', 'hris_lowongan', $row->id,
                in_array('biaya_per_orang', $berubah, true) ? ['biaya_per_orang' => ['lama' => $biayaLama, 'baru' => $row->biaya_per_orang]] : []);
        }

        return $row->fresh();
    }

    private function samaDenganRow(HrisLowongan $row, string $kunci, mixed $nilai): bool
    {
        if ($kunci === 'posisi' || $kunci === 'kriteria') {
            return trim(self::s($nilai)) === trim((string) $row->{$kunci});
        }

        return $nilai === null ? $row->{$kunci} === null : (int) $nilai === (int) $row->{$kunci};
    }

    /** @return array<int,string> canonical order, no duplicates; empty list is allowed */
    private static function waktuKerja(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Waktu kerja harus berupa daftar pilihan.', 422);
        }
        $pilih = array_values(array_unique(array_map(fn ($x) => strtoupper(self::s($x)), $v)));
        if (array_diff($pilih, HrisKarirService::WAKTU) !== []) {
            throw new HrisError('validation_failed', 'Waktu kerja hanya boleh Pagi, Sore, Malam, atau Bergantian.', 422);
        }

        return array_values(array_intersect(HrisKarirService::WAKTU, $pilih));
    }

    private static function usiaMin(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v) || (int) $v < 15 || (int) $v > 70) {
            throw new HrisError('validation_failed', 'Usia minimal harus antara 15 dan 70 tahun, atau dikosongkan.', 422);
        }

        return (int) $v;
    }

    private static function tampil(mixed $v): string
    {
        $t = strtoupper(self::s($v));
        if (! in_array($t, ['WEBSITE', 'LINK'], true)) {
            throw new HrisError('validation_failed', 'Tampil harus WEBSITE atau LINK.', 422);
        }

        return $t;
    }

    /**
     * Give a published Lowongan its stable slug (from the position, `-2`, `-3`
     * on a clash) and its random link code. The slug never changes afterwards,
     * even when the position is edited, so shared links keep working.
     */
    private function beriAlamat(HrisLowongan $row): HrisLowongan
    {
        $dasar = Str::slug(mb_substr((string) $row->posisi, 0, 100));
        $dasar = $dasar === '' ? 'lowongan' : $dasar;
        for ($i = 1; $i <= 6; $i++) {
            $slug = $i === 1 ? $dasar : $dasar.'-'.$i;
            if (HrisLowongan::query()->where('slug', $slug)->where('id', '!=', $row->id)->exists()) {
                continue;
            }
            try {
                $row->fill(['slug' => $slug, 'kode_link' => $row->kode_link ?: self::kodeLink()])->save();

                return $row;
            } catch (UniqueConstraintViolationException) {
                // Another publish took this slug a moment ago: try the next suffix.
            }
        }
        $row->fill(['slug' => $dasar.'-'.strtolower(Str::random(6)), 'kode_link' => $row->kode_link ?: self::kodeLink()])->save();

        return $row;
    }

    private static function kodeLink(): string
    {
        $huruf = 'abcdefghjkmnpqrstuvwxyz23456789';
        $kode = '';
        for ($i = 0; $i < 8; $i++) {
            $kode .= $huruf[random_int(0, strlen($huruf) - 1)];
        }

        return $kode;
    }

    public function terbitkan(array $me, HrisLowongan $row, array $in): HrisLowongan
    {
        $this->assertHrAtauSuperadmin($me, 'Menerbitkan lowongan');

        return DB::connection('core')->transaction(function () use ($me, $row, $in) {
            $row = HrisLowongan::query()->lockForUpdate()->findOrFail($row->id);
            HrisDivisiService::assertVersion($row->version, $in);
            if ($row->status !== 'DRAF' || trim((string) $row->posisi) === '' || (int) $row->jumlah < 1) {
                throw new HrisError('validation_failed', 'Posisi dan jumlah wajib diisi sebelum terbit.', 422);
            }
            $tampil = array_key_exists('tampil', $in) ? self::tampil($in['tampil']) : ($row->tampil ?: 'WEBSITE');
            $row->fill(['status' => 'BUKA', 'terbit_at' => now(), 'terbit_oleh' => mb_substr(self::s($me['name'] ?? ''), 0, 120),
                'tampil' => $tampil])->save();
            if ($row->slug === null) {
                $row = $this->beriAlamat($row);
            }
            $this->audit->record(self::s($me['name'] ?? ''), 'lowongan_diterbitkan', 'hris_lowongan', $row->id, ['tampil' => $tampil]);

            return $row->fresh();
        });
    }

    /**
     * HR checks first. A configured approver or superadmin may decide the
     * second step; an empty approver list makes HR's approval final.
     */
    public function putusPermintaan(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        $nama = self::s($me['name'] ?? '');

        return DB::connection('core')->transaction(function () use ($me, $row, $in, $nama) {
            $row = HrisPermintaanTenaga::query()->lockForUpdate()->findOrFail($row->id);
            HrisDivisiService::assertVersion($row->version, $in);
            $nilaiLama = ['jumlah_final' => $row->jumlah_final, 'alasan_ubah' => $row->alasan_ubah, 'biaya_per_orang' => $row->biaya_per_orang];
            $status = strtoupper(self::s($in['status'] ?? ''));
            if (! in_array($status, ['DISETUJUI', 'DITOLAK', 'DIKEMBALIKAN'], true)) {
                throw new HrisError('validation_failed', 'Keputusan tidak dikenal.', 422);
            }
            $nota = mb_substr(self::s($in['nota'] ?? ''), 0, 255);
            if (in_array($status, ['DITOLAK', 'DIKEMBALIKAN'], true) && $nota === '') {
                throw new HrisError('validation_failed', 'Catatan wajib diisi untuk keputusan ini.', 422);
            }
            $perubahan = [];
            if (array_key_exists('jumlah_final', $in)) {
                $final = (int) $in['jumlah_final'];
                if ($final < 1 || $final > 100) {
                    throw new HrisError('validation_failed', 'Jumlah akhir harus 1 sampai 100.', 422);
                }
                $alasan = mb_substr(self::s($in['alasan_ubah'] ?? ''), 0, 255);
                if ($final !== (int) $row->jumlah && $alasan === '') {
                    throw new HrisError('validation_failed', 'Alasan perubahan jumlah wajib diisi.', 422);
                }
                $perubahan['jumlah_final'] = $final;
                $perubahan['alasan_ubah'] = $alasan;
            }
            if (array_key_exists('biaya_per_orang', $in)) {
                $biaya = $in['biaya_per_orang'];
                if ($biaya !== null && (! is_numeric($biaya) || (int) $biaya < 0)) {
                    throw new HrisError('validation_failed', 'Biaya per orang tidak valid.', 422);
                }
                $perubahan['biaya_per_orang'] = $biaya === null ? null : (int) $biaya;
            }
            if ($row->status === 'MENUNGGU_HR') {
                $this->assertHrAtauSuperadmin($me, 'Memutus permintaan tenaga');
                if ($status === 'DISETUJUI' && ! array_key_exists('jumlah_final', $perubahan)) {
                    $perubahan['jumlah_final'] = $row->jumlah_final ?? $row->jumlah;
                    $perubahan['alasan_ubah'] = $row->alasan_ubah ?? '';
                }
                $setting = $this->settings->get('rekrutmenPenyetuju', []);
                $tujuan = $status === 'DISETUJUI' && is_array($setting) && $setting !== [] ? 'MENUNGGU_SETUJU' : $status;
                if ($status === 'DISETUJUI' && $tujuan === 'DISETUJUI') {
                    $this->bukaLowongan($row, $perubahan);
                }
                $row->fill($perubahan + ['hr_oleh' => mb_substr($nama, 0, 120), 'hr_at' => PunchRules::ms(), 'hr_nota' => $nota, 'status' => $tujuan])->save();
            } elseif ($row->status === 'MENUNGGU_SETUJU') {
                $isSuper = $this->access->isSuperadmin(self::s($me['id'] ?? ''));
                if (! $isSuper && ! $this->lingkup->isPenyetujuRekrutmen($me)) {
                    throw new HrisError('forbidden', 'Anda bukan Penyetuju Rekrutmen.', 403);
                }
                if ($perubahan !== []) {
                    throw new HrisError('validation_failed', 'Kembalikan permintaan ke HR sebelum mengubah jumlah atau biaya.', 422);
                }
                $row->fill(['owner_oleh' => mb_substr($nama, 0, 120), 'owner_at' => PunchRules::ms(), 'owner_nota' => $nota, 'status' => $status])->save();
                if ($status === 'DISETUJUI') {
                    $this->bukaLowongan($row);
                }
            } else {
                throw new HrisError('already_decided', 'Permintaan ini sudah berubah. Muat ulang dulu.', 409);
            }
            $rincian = [];
            foreach (array_keys(array_intersect_key($perubahan, $nilaiLama)) as $kunci) {
                $rincian[$kunci] = ['lama' => $nilaiLama[$kunci], 'baru' => $perubahan[$kunci]];
            }
            $this->audit->record($nama, 'permintaan_diputus', 'hris_permintaan_tenaga', $row->id, ['status' => $row->status, 'perubahan' => $rincian]);

            return $row->fresh();
        });
    }

    public function batalPermintaan(array $me, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
    {
        HrisDivisiService::assertVersion($row->version, $in);
        if (in_array($row->status, ['DISETUJUI', 'DITOLAK', 'DIBATALKAN'], true)) {
            throw new HrisError('validation_failed', 'Permintaan ini sudah final.', 422);
        }
        if ($row->pemohon_id !== self::s($me['id'] ?? '') && ! $this->lingkup->isHr($me)) {
            throw new HrisError('forbidden', 'Hanya pemohon atau HR yang bisa membatalkan.', 403);
        }
        $row->fill(['status' => 'DIBATALKAN'])->save();
        $this->audit->record(self::s($me['name'] ?? ''), 'permintaan_dibatalkan', 'hris_permintaan_tenaga', $row->id, []);

        return $row->fresh();
    }

    private function bukaLowongan(HrisPermintaanTenaga $row, array $perubahan = []): HrisLowongan
    {
        $ada = HrisLowongan::query()->where('permintaan_id', $row->id)->first();
        if ($ada) {
            return $ada;
        }

        return HrisLowongan::query()->create(['permintaan_id' => $row->id,
            'divisi' => $row->divisi, 'jenis_kerja' => $row->jenis_kerja ?: 'KARYAWAN',
            'jumlah' => $perubahan['jumlah_final'] ?? $row->jumlah_final ?? $row->jumlah,
            'biaya_per_orang' => $perubahan['biaya_per_orang'] ?? $row->biaya_per_orang,
            'posisi' => $row->posisi, 'kriteria' => $row->kualifikasi, 'deskripsi' => null, 'status' => 'DRAF']);
    }

    // ---------------------------------------------------------------- vacancies

    public function daftarLowongan(bool $termasukTutup): array
    {
        $q = HrisLowongan::query()
            ->leftJoin('hris_divisi', 'hris_divisi.kode', '=', 'hris_lowongan.divisi')
            ->select('hris_lowongan.*', 'hris_divisi.nama as divisi_nama')
            ->orderByDesc('hris_lowongan.created_at');
        if (! $termasukTutup) {
            $q->where('hris_lowongan.status', 'BUKA');
        }
        $rows = $q->limit(200)->get();
        $asal = $this->asalHitung($rows->pluck('id')->all());
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->bentukLowongan($r, $asal[$r->id] ?? []);
        }

        return $out;
    }

    /**
     * Website applicants per Lowongan, grouped by `asal` (a missing `asal` is
     * counted as "langsung"). One grouped query for the whole list.
     *
     * @param  array<int,string>  $ids
     * @return array<string,array<string,int>> lowongan id => asal => count
     */
    private function asalHitung(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (HrisLamaran::query()->where('sumber', 'WEBSITE')->whereIn('lowongan_id', $ids)
            ->selectRaw('lowongan_id, asal, count(*) as n')->groupBy('lowongan_id', 'asal')->get() as $r) {
            $kunci = $r->asal === null || $r->asal === '' ? 'langsung' : (string) $r->asal;
            $out[(string) $r->lowongan_id][$kunci] = ($out[(string) $r->lowongan_id][$kunci] ?? 0) + (int) $r->n;
        }
        // Largest source first, then by name, so the order is stable on every database.
        foreach ($out as &$hitung) {
            uksort($hitung, fn (string $a, string $b): int => [$hitung[$b], $a] <=> [$hitung[$a], $b]);
        }
        unset($hitung);

        return $out;
    }

    /** @param  array<string,int>|null  $asalHitung already counted by daftarLowongan(); null = count this one now */
    public function bentukLowongan(HrisLowongan $r, ?array $asalHitung = null): array
    {
        $asalHitung ??= $this->asalHitung([$r->id])[$r->id] ?? [];
        $attributes = $r->getAttributes();
        $divisiNama = array_key_exists('divisi_nama', $attributes)
            ? $r->divisi_nama
            : HrisDivisi::query()->where('kode', $r->divisi)->value('nama');

        $hitung = $this->lamaran->hitungPerTahap($r->id);

        return ['id' => $r->id, 'permintaan_id' => $r->permintaan_id, 'posisi' => $r->posisi,
            'divisi' => $r->divisi, 'divisi_nama' => $divisiNama,
            'jenis_kerja' => $r->jenis_kerja, 'jumlah' => (int) $r->jumlah,
            'biaya_per_orang' => $r->biaya_per_orang === null ? null : (int) $r->biaya_per_orang,
            'deskripsi' => $r->deskripsi, 'tutup_tgl' => $r->tutup_tgl?->format('Y-m-d'),
            'terbit_at' => $r->terbit_at?->toISOString(), 'terbit_oleh' => $r->terbit_oleh,
            'kriteria' => $r->kriteria, 'syarat_wajib' => $r->syarat_wajib, 'saring' => HrisSaringCepat::atur($r),
            'kriteria_dilewati' => HrisCvAnalisa::dilewati($r), 'status' => $r->status, 'berubah' => (int) $r->version,
            'hitung' => $hitung, 'diterima' => $hitung['DITERIMA'], 'menunggu' => $this->lamaran->hitungMenunggu($r->id),
            'slug' => $r->slug, 'kode_link' => $r->kode_link, 'tampil' => $r->tampil ?: 'WEBSITE',
            'tentang_peran' => $r->tentang_peran, 'tanggung_jawab' => $r->tanggung_jawab,
            'kualifikasi_publik' => $r->kualifikasi_publik, 'waktu_kerja' => array_values((array) ($r->waktu_kerja ?? [])),
            'usia_min' => $r->usia_min === null ? null : (int) $r->usia_min, 'url_publik' => self::urlPublik($r),
            // Cast to an object so an empty count still encodes as {} and not [].
            'asal_hitung' => (object) $asalHitung];
    }

    /** The address HR copies: `/lowongan/{slug}`, or `/lowongan/{slug}-{kode}` for a link-only Lowongan. Null until published. */
    public static function urlPublik(HrisLowongan $r): ?string
    {
        if ($r->slug === null) {
            return null;
        }
        $akhir = $r->tampil === 'LINK' && $r->kode_link ? $r->slug.'-'.$r->kode_link : $r->slug;

        return (string) config('laksamana.karir.url').'/lowongan/'.$akhir;
    }

    /**
     * A new DRAF copy of a Lowongan, whatever its status, for a vacancy that
     * repeats. Copies the position, headcount, cost, text and public copy.
     * Never the address (slug, link code), the publish stamp, the closing date
     * or the link to the manpower request (that column is unique, and the
     * request already belongs to the source).
     */
    public function duplikat(array $me, HrisLowongan $sumber): HrisLowongan
    {
        $this->assertHrAtauSuperadmin($me, 'Menduplikat lowongan');

        return DB::connection('core')->transaction(function () use ($me, $sumber) {
            $baru = HrisLowongan::query()->create([
                'divisi' => $sumber->divisi, 'posisi' => $sumber->posisi, 'jenis_kerja' => $sumber->jenis_kerja,
                'jumlah' => $sumber->jumlah, 'biaya_per_orang' => $sumber->biaya_per_orang,
                'deskripsi' => $sumber->deskripsi, 'kriteria' => $sumber->kriteria, 'syarat_wajib' => $sumber->syarat_wajib, 'status' => 'DRAF',
                'tentang_peran' => $sumber->tentang_peran, 'tanggung_jawab' => $sumber->tanggung_jawab,
                'kualifikasi_publik' => $sumber->kualifikasi_publik, 'waktu_kerja' => $sumber->waktu_kerja,
                'usia_min' => $sumber->usia_min, 'tampil' => $sumber->tampil ?: 'WEBSITE',
            ] + ($sumber->saring === null ? [] : ['saring' => $sumber->saring]));
            $this->audit->record(self::s($me['name'] ?? ''), 'lowongan_diduplikat', 'hris_lowongan', $baru->id, ['sumber_id' => $sumber->id]);

            return $baru->fresh();
        });
    }

    public function tutupLowongan(array $me, HrisLowongan $row, array $in): HrisLowongan
    {
        $this->assertHrAtauSuperadmin($me, 'Menutup lowongan');

        return DB::connection('core')->transaction(function () use ($me, $row, $in) {
            $row = HrisLowongan::query()->lockForUpdate()->findOrFail($row->id);
            HrisDivisiService::assertVersion($row->version, $in);
            $row->fill(['status' => 'TUTUP'])->save();
            $ditolak = self::ya($in['tolak_sisa'] ?? false) ? $this->lamaran->tolakSisa($me, $row) : 0;
            $this->audit->record(self::s($me['name'] ?? ''), 'lowongan_ditutup', 'hris_lowongan', $row->id,
                ['tolak_sisa' => $ditolak]);

            return $row->fresh();
        });
    }
}
