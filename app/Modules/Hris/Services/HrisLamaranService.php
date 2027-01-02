<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisKarirPersetujuan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLamaranRiwayat;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Models\HrisWawancara;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Recruitment Phase 2 (ADR-0013, plan 2026-11-09): Kandidat is one person,
 * Lamaran is that person applying to one Lowongan. HR finds people by name;
 * the phone number only warns about a likely duplicate, because two people
 * may share one number. Stages move forward only, except an explicit,
 * audited "batalkan" of a final decision. AI never moves a stage.
 *
 * Callers (HrisLamaranController) have already checked the HR-or-superadmin
 * gate; this service trusts its $me.
 */
final class HrisLamaranService
{
    public const PRASELEKSI = 'PRASELEKSI';

    public const ARSIP = 'ARSIP';

    public const AKTIF = ['BARU', 'DISARING', 'INTERVIEW', 'DITAWARI'];

    public const BELUM_SELESAI = [self::PRASELEKSI, ...self::AKTIF];

    public const AKHIR = ['DITERIMA', 'DITOLAK', 'MUNDUR'];

    public const SEMUA = ['BARU', 'DISARING', 'INTERVIEW', 'DITAWARI', 'DITERIMA', 'DITOLAK', 'MUNDUR'];

    public const SUMBER = ['WA', 'DATANG', 'RUJUKAN', 'MEDSOS', 'ARSIP', 'LAINNYA', 'WEBSITE'];

    public const ALASAN_KUOTA = 'Kuota sudah penuh';

    /** HR keeps a good candidate for later: ends the application, stays in the buffer. */
    public const ALASAN_BUFFER = 'Disimpan ke buffer';

    /** The CV fails a must-have requirement; set by HrisCvArsip on HR's press. */
    public const ALASAN_SYARAT = 'Tidak memenuhi syarat wajib';

    /** HR archived a waiting applicant from Daftar Calon. */
    public const ALASAN_BELUM_COCOK = 'Belum cocok';

    public const ALASAN_LAINNYA = 'Lainnya';

    private const PER_HALAMAN = 30;

    public function __construct(
        private readonly HrisAuditService $audit,
        private readonly HrisSettingsService $settings,
        private readonly CvBerkas $cv,
        private readonly HrisCvAnalisa $analisa,
        private readonly HrisTandaPelamar $tanda,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function ya(mixed $v): bool
    {
        return filter_var($v, FILTER_VALIDATE_BOOL);
    }

    private static function nama(array $me): string
    {
        return self::s($me['name'] ?? '');
    }

    // ---------------------------------------------------------------- search

    /** Suggestions while HR types a name (or a full phone number). */
    public function cariKandidat(string $q): array
    {
        $q = self::s($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $query = HrisKandidat::query()->orderByDesc('terakhir_aktif_at')->limit(8);
        $digit = preg_replace('/\D/', '', $q) ?? '';
        if (strlen($digit) >= 8 && strlen($digit) >= mb_strlen(preg_replace('/[\s+().-]/', '', $q) ?? '')) {
            try {
                $query->where('hp_hash', NomorHp::hash($q));
            } catch (HrisError) {
                return [];
            }
        } else {
            $like = self::like($q);
            $query->where(fn ($w) => $w->where('nama', 'like', $like.'%')->orWhere('nama', 'like', '% '.$like.'%'));
        }

        return $query->get()->map(fn (HrisKandidat $k) => $this->ringkasKandidat($k))->all();
    }

    private static function like(string $v): string
    {
        return addcslashes($v, '%_\\');
    }

    private function ringkasKandidat(HrisKandidat $k): array
    {
        return ['id' => $k->id, 'nama' => $k->nama, 'hp_samar' => $this->samar($k),
            'lamaran_terakhir' => $this->lamaranTerakhir($k->id)];
    }

    private function samar(HrisKandidat $k): string
    {
        try {
            return NomorHp::samar((string) $k->hp);
        } catch (\Throwable) {
            return '';
        }
    }

    private function lamaranTerakhir(string $kandidatId): ?array
    {
        $l = HrisLamaran::query()->where('kandidat_id', $kandidatId)->orderByDesc('created_at')->first();
        if (! $l) {
            return null;
        }
        $low = HrisLowongan::query()->find($l->lowongan_id);

        return ['posisi' => $low?->posisi, 'tahap' => $l->tahap, 'tanggal' => $l->created_at?->format('Y-m-d')];
    }

    // ---------------------------------------------------------------- create

    /**
     * Without a vacancy the CV is kept on the applicant list, to be compared
     * with vacancies that open later.
     *
     * @param  array{id:string,name:string}  $me
     */
    public function buatLamaran(array $me, ?HrisLowongan $low, array $in): HrisLamaran
    {
        $sumber = strtoupper(self::s($in['sumber'] ?? ''));
        if (! in_array($sumber, self::SUMBER, true)) {
            throw new HrisError('validation_failed', 'Sumber lamaran tidak dikenal.', 422);
        }
        $catatan = mb_substr(self::s($in['catatan'] ?? ''), 0, 1000);
        $cvBaru = is_string($in['cv'] ?? null) && trim($in['cv']) !== ''
            ? $this->cv->unggah($in['cv'], self::s($in['cv_nama'] ?? 'cv'))
            : null;

        try {
            return DB::connection('core')->transaction(function () use ($me, $low, $in, $sumber, $catatan, $cvBaru) {
                $low = $low === null ? null : HrisLowongan::query()->lockForUpdate()->findOrFail($low->id);
                if ($low?->status === 'TUTUP') {
                    throw new HrisError('lowongan_tutup', 'Lowongan ini sudah ditutup. Lamaran baru tidak bisa dicatat.', 409);
                }
                $kandidatId = self::s($in['kandidat_id'] ?? '');
                $kandidat = $kandidatId !== ''
                    ? $this->kandidatLama($kandidatId, $low)
                    : $this->kandidatBaru($in, $sumber);

                $cv = $cvBaru;
                if ($cv === null && $kandidatId !== '' && self::ya($in['pakai_cv_lama'] ?? true)) {
                    $cv = $this->salinCvTerakhir($kandidat->id);
                }
                $sekarang = PunchRules::ms();
                $lamaran = HrisLamaran::query()->create([
                    'kandidat_id' => $kandidat->id, 'lowongan_id' => $low?->id,
                    'tahap' => $low === null || self::ya($in['ke_daftar_calon'] ?? false) ? self::PRASELEKSI : 'BARU',
                    'sumber' => $sumber, 'catatan' => $catatan,
                    'cv_path' => $cv['path'] ?? null, 'cv_nama' => $cv['nama'] ?? null, 'teks_cv' => $cv['teks'] ?? null,
                ]);
                $this->riwayat($me, $lamaran, '', $lamaran->tahap, '', '');
                $kandidat->fill(['terakhir_aktif_at' => $sekarang, 'hapus_setelah' => null])->save();
                $this->audit->record(self::nama($me), 'lamaran_dibuat', 'hris_lamaran', $lamaran->id,
                    ['lowongan_id' => $low?->id, 'kandidat_id' => $kandidat->id, 'kandidat_baru' => $kandidatId === '',
                        'ada_cv' => $cv !== null]);
                $this->analisa->tempel($lamaran);

                return $lamaran;
            });
        } catch (\Throwable $e) {
            // The file was stored before the transaction; do not leave it orphaned.
            $this->cv->hapus($cvBaru['path'] ?? null);
            throw $e;
        }
    }

    private function kandidatLama(string $id, ?HrisLowongan $low): HrisKandidat
    {
        $k = HrisKandidat::query()->lockForUpdate()->find($id);
        if (! $k) {
            throw new HrisError('not_found', 'Kandidat tidak ada.', 404);
        }
        // The unique key does not cover rows without a vacancy, so one waiting row per person is kept here.
        $ada = HrisLamaran::query()->where('kandidat_id', $k->id)
            ->when($low === null, fn ($q) => $q->whereNull('lowongan_id')->where('tahap', self::PRASELEKSI),
                fn ($q) => $q->where('lowongan_id', $low->id))->value('id');
        if ($ada) {
            throw new HrisError('lamaran_sudah_ada', $k->nama.($low === null ? ' sudah ada di daftar calon.' : ' sudah tercatat di lowongan ini.'), 409, ['lamaran_id' => $ada]);
        }

        return $k;
    }

    private function kandidatBaru(array $in, string $sumber): HrisKandidat
    {
        $nama = mb_substr(self::s($in['nama'] ?? ''), 0, 120);
        if ($nama === '') {
            throw new HrisError('validation_failed', 'Nama kandidat wajib diisi.', 422);
        }
        $hpMentah = self::s($in['hp'] ?? '');
        if ($hpMentah === '') {
            throw new HrisError('validation_failed', 'Nomor HP wajib diisi.', 422);
        }
        $hp = NomorHp::normal($hpMentah);
        $hash = NomorHp::hash($hp);
        if (! self::ya($in['tetap_baru'] ?? false)) {
            $sama = HrisKandidat::query()->where('hp_hash', $hash)->orderByDesc('terakhir_aktif_at')->first();
            if ($sama) {
                throw new HrisError('hp_sudah_ada', 'Nomor ini juga dipakai '.$sama->nama.'. Orang yang sama?', 409,
                    ['kandidat' => $this->ringkasKandidat($sama)]);
            }
        }
        $email = self::s($in['email'] ?? '');

        return HrisKandidat::query()->create([
            'nama' => $nama, 'hp' => $hp, 'hp_hash' => $hash,
            'email' => $email === '' ? null : mb_substr($email, 0, 190),
            'domisili' => self::s($in['domisili'] ?? '') === '' ? null : mb_substr(self::s($in['domisili']), 0, 120),
            'catatan' => '', 'tag' => [], 'sumber_awal' => $sumber, 'terakhir_aktif_at' => PunchRules::ms(),
        ]);
    }

    /** @return array{path:string,nama:string,teks:?string}|null */
    private function salinCvTerakhir(string $kandidatId): ?array
    {
        $l = HrisLamaran::query()->where('kandidat_id', $kandidatId)->whereNotNull('cv_path')
            ->orderByDesc('created_at')->first();
        if (! $l) {
            return null;
        }
        $path = $this->cv->salin((string) $l->cv_path);

        return $path === null ? null : ['path' => $path, 'nama' => (string) $l->cv_nama, 'teks' => $l->teks_cv];
    }

    // ---------------------------------------------------------------- read

    /** @return array{0:array<int,array>,1:array} rows and meta */
    public function daftarLamaran(string $lowonganId, string $tahap, int $halaman): array
    {
        $tahap = strtoupper(self::s($tahap));
        if ($tahap !== '' && $tahap !== 'SELESAI' && ! in_array($tahap, self::SEMUA, true)) {
            throw new HrisError('validation_failed', 'Tahap tidak dikenal.', 422);
        }
        $dasar = HrisLamaran::query()
            ->whereIn('hris_lamaran.tahap', self::SEMUA)
            ->join('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id');
        $low = null;
        if ($lowonganId !== '') {
            $low = HrisLowongan::query()->find($lowonganId);
            if (! $low) {
                throw new HrisError('not_found', 'Lowongan tidak ada.', 404);
            }
            $dasar->where('hris_lamaran.lowongan_id', $low->id);
        } else {
            $dasar->whereIn('hris_lowongan.status', ['DRAF', 'BUKA']);
        }

        $perTahap = array_fill_keys(self::SEMUA, 0);
        foreach ((clone $dasar)->selectRaw('hris_lamaran.tahap as t, count(*) as n')->groupBy('hris_lamaran.tahap')->get() as $r) {
            $perTahap[(string) $r->t] = (int) $r->n;
        }
        $ringkasan = ['per_tahap' => $perTahap,
            'aktif' => array_sum(array_intersect_key($perTahap, array_flip(self::AKTIF))),
            'selesai' => array_sum(array_intersect_key($perTahap, array_flip(self::AKHIR)))];
        if ($low) {
            $ringkasan['diterima'] = $perTahap['DITERIMA'];
            $ringkasan['jumlah'] = (int) $low->jumlah;
        }

        $q = (clone $dasar)
            ->join('hris_kandidat', 'hris_kandidat.id', '=', 'hris_lamaran.kandidat_id')
            ->select('hris_lamaran.*', 'hris_kandidat.nama as kandidat_nama',
                'hris_lowongan.posisi as low_posisi', 'hris_lowongan.divisi as low_divisi',
                'hris_lowongan.jenis_kerja as low_jenis_kerja', 'hris_lowongan.kriteria as low_kriteria');
        if ($tahap === 'SELESAI') {
            $q->whereIn('hris_lamaran.tahap', self::AKHIR);
        } elseif ($tahap !== '') {
            $q->where('hris_lamaran.tahap', $tahap);
        }
        $total = (clone $q)->count();
        $halaman = max(1, $halaman);
        $rows = $q->orderByDesc('hris_lamaran.created_at')
            ->offset(($halaman - 1) * self::PER_HALAMAN)->limit(self::PER_HALAMAN)->get();
        $namaDivisi = $this->namaDivisi($rows->pluck('low_divisi')->all());

        $jadwalByLamaran = [];
        $lamaranIds = $rows->pluck('id')->all();
        if ($lamaranIds !== []) {
            foreach (HrisWawancara::query()->whereIn('lamaran_id', $lamaranIds)->where('status', 'TERJADWAL')
                ->orderBy('mulai_at')->get() as $jadwal) {
                $jadwalByLamaran[$jadwal->lamaran_id] ??= ['id' => $jadwal->id, 'mulai_at' => (int) $jadwal->mulai_at,
                    'jenis' => $jadwal->jenis, 'status' => $jadwal->status];
            }
        }
        $now = PunchRules::ms();
        $batas = HrisRekrutmenWaktu::batasHari($this->settings->get('rekrutmenBatasHari'));
        $masuk = $this->masukTahapMs($rows->all());
        $analisa = $this->analisa->ringkas($lamaranIds);

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => $r->id, 'kandidat_id' => $r->kandidat_id, 'nama' => $r->kandidat_nama,
                'lowongan_id' => $r->lowongan_id, 'posisi' => $r->low_posisi,
                'divisi' => $r->low_divisi, 'divisi_nama' => $namaDivisi[$r->low_divisi] ?? null,
                'jenis_kerja' => $r->low_jenis_kerja, 'tahap' => $r->tahap, 'sumber' => $r->sumber,
                'asal' => $r->asal, 'nomor_sama' => (bool) $r->nomor_sama,
                'ada_cv' => $r->cv_path !== null, 'cocok' => $this->persenCocok($r->teks_cv, $r->low_kriteria, $r->low_posisi),
                'analisa' => $analisa[$r->id] ?? null,
                'dibuat' => $r->created_at?->getTimestampMs(),
                'berubah' => (int) $r->version, 'jadwal_berikut' => $jadwalByLamaran[$r->id] ?? null,
                'konversi' => $r->konversi, 'aksi' => self::aksi((string) $r->tahap, (string) $r->low_jenis_kerja,
                    $r->konversi, $jadwalByLamaran[$r->id] ?? null, $now)]
                + self::sla((string) $r->tahap, $masuk[$r->id] ?? $now, $now, $batas);
        }

        return [$out, ['ringkasan' => $ringkasan, 'halaman' => $halaman, 'per_halaman' => self::PER_HALAMAN, 'total' => $total]];
    }

    /** Share of the vacancy criteria found in the CV text; null when either is missing. */
    private function persenCocok(?string $teks, ?string $kriteria, ?string $posisi): ?int
    {
        if ($teks === null || trim($teks) === '') {
            return null;
        }

        return HrisCvPemindai::cocok($teks, $kriteria, $posisi)['persen'] ?? null;
    }

    /**
     * Applications that stayed past their stage limit, the most overdue first.
     * Feeds the recruitment dashboard; the full list stays in daftarLamaran.
     *
     * @return array{total:int,baris:array<int,array<string,mixed>>}
     */
    public function lamaranLewat(int $maks): array
    {
        $rows = HrisLamaran::query()
            ->join('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id')
            ->join('hris_kandidat', 'hris_kandidat.id', '=', 'hris_lamaran.kandidat_id')
            ->whereIn('hris_lamaran.tahap', self::AKTIF)
            ->select('hris_lamaran.id', 'hris_lamaran.tahap', 'hris_lamaran.created_at', 'hris_kandidat.nama as kandidat_nama',
                'hris_lowongan.posisi as low_posisi')
            ->get();
        $now = PunchRules::ms();
        $batas = HrisRekrutmenWaktu::batasHari($this->settings->get('rekrutmenBatasHari'));
        $masuk = $this->masukTahapMs($rows->all());
        $lewat = [];
        foreach ($rows as $r) {
            $sla = self::sla((string) $r->tahap, $masuk[$r->id] ?? $now, $now, $batas);
            if ($sla['status_sla'] === 'lewat') {
                $lewat[] = ['id' => $r->id, 'nama' => $r->kandidat_nama, 'posisi' => $r->low_posisi, 'tahap' => $r->tahap,
                    'hari_lewat' => $sla['hari_di_tahap'] - $sla['batas_hari']];
            }
        }
        usort($lewat, fn (array $a, array $b) => $b['hari_lewat'] <=> $a['hari_lewat']);

        return ['total' => count($lewat), 'baris' => array_slice($lewat, 0, $maks)];
    }

    /** @param  array<int,mixed>  $kode  @return array<string,string> */
    private function namaDivisi(array $kode): array
    {
        $kode = array_values(array_unique(array_filter(array_map('strval', $kode))));

        return $kode === [] ? [] : HrisDivisi::query()->whereIn('kode', $kode)->pluck('nama', 'kode')->all();
    }

    public function detailLamaran(HrisLamaran $l): array
    {
        $k = HrisKandidat::query()->findOrFail($l->kandidat_id);
        $low = HrisLowongan::query()->find($l->lowongan_id);
        $lain = [];
        foreach (HrisLamaran::query()->where('kandidat_id', $k->id)->where('id', '!=', $l->id)
            ->orderByDesc('created_at')->get() as $x) {
            $lain[] = ['id' => $x->id, 'lowongan_id' => $x->lowongan_id,
                'posisi' => HrisLowongan::query()->whereKey($x->lowongan_id)->value('posisi'), 'tahap' => $x->tahap];
        }

        $wawancara = HrisWawancara::query()->where('lamaran_id', $l->id)->orderByDesc('mulai_at')->get()
            ->map(fn (HrisWawancara $w) => HrisWawancara::bentuk($w))->all();
        $penawaran = HrisPenawaran::query()->where('lamaran_id', $l->id)->orderByDesc('versi')->get()
            ->map(fn (HrisPenawaran $p) => HrisPenawaran::bentuk($p))->all();
        $jadwal = collect($wawancara)->first(fn (array $w) => $w['status'] === 'TERJADWAL');

        $now = PunchRules::ms();
        $masuk = $this->masukTahapMs([$l]);

        $teks = (string) $l->teks_cv;

        return $this->bentukLamaran($l, $low)
            + ['divisi_nama' => $this->namaDivisi([$low?->divisi])[(string) $low?->divisi] ?? null,
                'cocok' => trim($teks) === '' ? null : HrisCvPemindai::cocok($teks, $low?->kriteria, $low?->posisi),
                'profil_cv' => trim($teks) === '' ? null : HrisCvPemindai::profil($teks),
                'cv_terbaca' => trim($teks) !== '',
                'analisa' => $this->analisa->untuk([$l])[$l->id] ?? null,
                'saring' => HrisCvAnalisaDaftar::saringUntuk($l, $k->domisili, HrisCvAnalisaDaftar::banding($low), $now),
                'tanda' => $this->tanda->untuk([$l], $now)[$l->id] ?? [],
                'permintaan_id' => $low?->permintaan_id]
            + self::sla((string) $l->tahap, $masuk[$l->id] ?? $now, $now, HrisRekrutmenWaktu::batasHari($this->settings->get('rekrutmenBatasHari')))
            + [
                'wawancara' => $wawancara,
                'penawaran' => $penawaran,
                'aksi' => self::aksi((string) $l->tahap, (string) ($low?->jenis_kerja ?? ''), $l->konversi, $jadwal, PunchRules::ms()),
                'konversi' => ['status' => $l->konversi, 'user_id' => $l->user_id, 'onboarding_id' => $l->onboarding_id, 'dw_pekerja_id' => $l->dw_pekerja_id],
                'kandidat' => $this->bentukKandidat($k, true),
                'lamaran_lain' => $lain,
                'riwayat' => $this->riwayatDari($l->id),
                'persetujuan' => HrisKarirPersetujuan::query()->where('lamaran_id', $l->id)->orderBy('waktu')->orderBy('jenis')->get()
                    ->map(fn (HrisKarirPersetujuan $p) => ['jenis' => $p->jenis, 'versi' => (int) $p->versi,
                        'setuju' => (bool) $p->setuju, 'waktu' => (int) $p->waktu])->all(),
            ];
    }

    /**
     * When each application entered its current stage: the newest history row,
     * or the day it was created if it has none (an application never moved).
     *
     * @param  iterable<HrisLamaran>  $lamaran
     * @return array<string,int>
     */
    private function masukTahapMs(iterable $lamaran): array
    {
        $out = [];
        $ids = [];
        foreach ($lamaran as $l) {
            $out[$l->id] = $l->created_at?->getTimestampMs() ?? PunchRules::ms();
            $ids[] = $l->id;
        }
        if ($ids !== []) {
            foreach (HrisLamaranRiwayat::query()->whereIn('lamaran_id', $ids)
                ->selectRaw('lamaran_id, max(waktu) as w')->groupBy('lamaran_id')->get() as $r) {
                $out[(string) $r->lamaran_id] = (int) $r->w;
            }
        }

        return $out;
    }

    /**
     * Time spent in the current stage against its limit. Final stages have
     * no limit, so their fields are null.
     *
     * @param  array<string,int>  $batas
     * @return array{hari_di_tahap:?int,batas_hari:?int,status_sla:?string}
     */
    private static function sla(string $tahap, int $masukMs, int $nowMs, array $batas): array
    {
        if (! in_array($tahap, self::AKTIF, true)) {
            return ['hari_di_tahap' => null, 'batas_hari' => null, 'status_sla' => null];
        }
        $hari = HrisRekrutmenWaktu::hari($masukMs, $nowMs);

        return ['hari_di_tahap' => $hari, 'batas_hari' => $batas[$tahap],
            'status_sla' => HrisRekrutmenWaktu::statusSla($hari, $batas[$tahap])];
    }

    private static function aksi(string $tahap, string $jenisKerja, ?string $konversi, ?array $jadwal, int $now): ?string
    {
        return match ($tahap) {
            'BARU' => 'SARING',
            'DISARING' => 'PANGGIL',
            'INTERVIEW' => $jadwal === null ? 'TAWARKAN' : ((int) $jadwal['mulai_at'] > $now ? 'LIHAT_JADWAL' : 'CATAT_HASIL'),
            'DITAWARI' => 'CATAT_JAWABAN',
            'DITERIMA' => $konversi === 'BELUM' ? ($jenisKerja === 'KARYAWAN' ? 'JADIKAN_KARYAWAN' : 'MASUKKAN_POOL')
                : ($konversi === 'PERLU_DILANJUTKAN' ? 'LANJUTKAN_KONVERSI' : null),
            default => null,
        };
    }

    private function bentukLamaran(HrisLamaran $l, ?HrisLowongan $low): array
    {
        return ['id' => $l->id, 'kandidat_id' => $l->kandidat_id, 'lowongan_id' => $l->lowongan_id,
            'posisi' => $low?->posisi, 'divisi' => $low?->divisi, 'jenis_kerja' => $low?->jenis_kerja,
            'lowongan_status' => $low?->status, 'kumpulan' => $low?->kumpulan() ?? false,
            'tahap' => $l->tahap, 'sumber' => $l->sumber, 'catatan' => $l->catatan,
            'alasan_tolak' => $l->alasan_tolak, 'alasan_catatan' => $l->alasan_catatan,
            'ada_cv' => $l->cv_path !== null, 'cv_nama' => $l->cv_nama, 'cv_jenis' => $this->cv->jenisBerkas($l->cv_path),
            'dibuat' => $l->created_at?->getTimestampMs(),
            'diputus_at' => $l->diputus_at === null ? null : (int) $l->diputus_at,
            'berubah' => (int) $l->version,
            'asal' => $l->asal, 'undangan_id' => $l->undangan_id, 'formulir' => $l->formulir,
            'nomor_sama' => (bool) $l->nomor_sama, 'nomor_bukti' => $l->nomor_bukti];
    }

    private function bentukKandidat(HrisKandidat $k, bool $bukaKontak): array
    {
        $out = ['id' => $k->id, 'nama' => $k->nama, 'hp_samar' => $this->samar($k),
            'domisili' => $k->domisili, 'catatan' => $k->catatan, 'tag' => array_values($k->tag ?? []),
            'sumber_awal' => $k->sumber_awal, 'terakhir_aktif_at' => (int) $k->terakhir_aktif_at,
            'hapus_setelah' => $k->hapus_setelah?->format('Y-m-d'), 'berubah' => (int) $k->version];
        if ($bukaKontak) {
            $out['hp'] = $k->hp;
            $out['email'] = $k->email;
        }

        return $out;
    }

    private function riwayatDari(string $lamaranId): array
    {
        return HrisLamaranRiwayat::query()->where('lamaran_id', $lamaranId)->orderByDesc('waktu')->orderByDesc('id')->get()
            ->map(fn (HrisLamaranRiwayat $r) => ['dari' => $r->dari, 'ke' => $r->ke, 'alasan' => $r->alasan,
                'catatan' => $r->catatan, 'oleh' => $r->oleh, 'waktu' => (int) $r->waktu])->all();
    }

    // ---------------------------------------------------------------- stages

    /** @param  array{id:string,name:string}  $me */
    public function pindahTahap(array $me, HrisLamaran $l, array $in): HrisLamaran
    {
        $ke = strtoupper(self::s($in['tahap'] ?? ''));
        if (! in_array($ke, self::SEMUA, true)) {
            throw new HrisError('validation_failed', 'Tahap tidak dikenal.', 422);
        }
        $alasan = self::s($in['alasan'] ?? '');
        $catatan = mb_substr(self::s($in['catatan'] ?? ''), 0, 500);
        if ($ke === 'DITOLAK') {
            $daftar = (array) $this->settings->get('rekrutmenAlasanTolak', []);
            if (! in_array($alasan, [self::ALASAN_BUFFER, self::ALASAN_SYARAT, self::ALASAN_BELUM_COCOK], true) && ($alasan === '' || ! in_array($alasan, $daftar, true))) {
                throw new HrisError('validation_failed', 'Pilih alasan penolakan.', 422);
            }
            if ($alasan === self::ALASAN_LAINNYA && $catatan === '') {
                throw new HrisError('validation_failed', 'Tulis catatan untuk alasan Lainnya.', 422);
            }
        }

        return DB::connection('core')->transaction(function () use ($me, $l, $in, $ke, $alasan, $catatan) {
            $tujuan = self::s($in['lowongan_id'] ?? '');
            $low = $ke === 'BARU' ? HrisLowongan::query()->lockForUpdate()->find($tujuan === '' ? $l->lowongan_id : $tujuan) : null;
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
            HrisDivisiService::assertVersion($l->version, $in);
            $dari = $l->tahap;
            if (in_array($dari, [...self::AKHIR, self::ARSIP], true)) {
                throw new HrisError('validation_failed', 'Lamaran ini sudah selesai. Pakai "Batalkan keputusan" bila salah.', 422);
            }
            $asalLowongan = (string) $l->lowongan_id;
            if ($dari === self::PRASELEKSI) {
                if (! in_array($ke, ['BARU', 'DITOLAK'], true)) {
                    throw new HrisError('validation_failed', 'Masukkan calon ke Pipeline sebelum melanjutkan proses seleksi.', 422);
                }
                if ($ke === 'BARU') {
                    if (! $low?->sedangDicari()) {
                        throw new HrisError('lowongan_tutup', 'Pilih lowongan aktif untuk memasukkan calon ke Pipeline.', 409);
                    }
                    if ($asalLowongan !== (string) $low->id) {
                        $this->kandidatLama($l->kandidat_id, $low);
                        $l->lowongan_id = $low->id;
                        if ($l->sumber === 'WEBSITE') {
                            $l->formulir = ($l->formulir ?? []) + ['lowongan_asal_id' => $asalLowongan];
                        }
                    }
                } else {
                    $ke = self::ARSIP;
                }
            } elseif ($tujuan !== '') {
                throw new HrisError('validation_failed', 'Lowongan hanya dapat dipilih saat calon masuk Pipeline.', 422);
            } elseif (in_array($ke, self::AKTIF, true) && ! ($dari === 'DISARING' && $ke === 'BARU')
                && array_search($ke, self::AKTIF, true) <= array_search($dari, self::AKTIF, true)) {
                throw new HrisError('validation_failed', 'Tahap lamaran hanya bisa maju, kecuali dari Disaring kembali ke Baru.', 422);
            }
            $lewatKuota = false;
            if ($ke === 'DITERIMA') {
                $low = HrisLowongan::query()->lockForUpdate()->findOrFail($l->lowongan_id);
                $terisi = HrisLamaran::query()->where('lowongan_id', $low->id)->where('tahap', 'DITERIMA')->count();
                if ($terisi >= (int) $low->jumlah) {
                    if (! self::ya($in['lewat_kuota'] ?? false)) {
                        throw new HrisError('kuota_penuh', $low->posisi.' sudah terisi '.$terisi.' dari '.(int) $low->jumlah.'.', 409,
                            ['terisi' => $terisi, 'jumlah' => (int) $low->jumlah]);
                    }
                    $lewatKuota = true;
                }
            }
            $ditolak = in_array($ke, ['DITOLAK', self::ARSIP], true);
            $akhir = in_array($ke, self::AKHIR, true) || $ke === self::ARSIP;
            $l->fill([
                'tahap' => $ke,
                'alasan_tolak' => $ditolak ? $alasan : null,
                'alasan_catatan' => $akhir ? $catatan : '',
                'diputus_at' => $akhir ? PunchRules::ms() : null,
            ])->save();
            $this->riwayat($me, $l, $dari, $ke, $ditolak ? $alasan : '', $catatan);
            $this->audit->record(self::nama($me), 'lamaran_pindah', 'hris_lamaran', $l->id,
                ['dari' => $dari, 'ke' => $ke] + ($ditolak ? ['alasan' => $alasan] : [])
                + ($asalLowongan !== (string) $l->lowongan_id ? ['lowongan_asal' => $asalLowongan, 'lowongan_tujuan' => $l->lowongan_id] : [])
                + ($lewatKuota ? ['lewat_kuota' => true] : []));
            $this->sentuhKandidat($l->kandidat_id);

            return $l->fresh();
        }, 3);
    }

    /**
     * Files several waiting applicants in one press. Each is moved on its own,
     * so one that can not move does not hold back the rest.
     *
     * @param  array{id:string,name:string}  $me
     * @param  array<int,array{lamaran_id:string,berubah:int}>  $calon
     * @param  string  $lowonganId  empty: each to the vacancy applied for
     * @return array{dipindah:array<int,string>,gagal:array<int,array{lamaran_id:string,nama:string,alasan:string}>}
     */
    public function keDaftarPipeline(array $me, array $calon, string $lowonganId): array
    {
        return $this->pindahkanCalon($calon, function (HrisLamaran $l, int $berubah) use ($me, $lowonganId): void {
            if ($lowonganId === '' && $l->lowongan_id === null) {
                throw new HrisError('validation_failed', 'Belum punya lowongan. Pilih lowongan tujuannya.', 422);
            }
            if ($lowonganId === '' && HrisLowongan::query()->find($l->lowongan_id)?->kumpulan() === true) {
                throw new HrisError('validation_failed', 'Masih di Kumpulan CV. Pilih lowongan tujuannya.', 422);
            }
            $this->pindahTahap($me, $l, ['tahap' => 'BARU', 'berubah' => $berubah] + ($lowonganId === '' ? [] : ['lowongan_id' => $lowonganId]));
        });
    }

    /**
     * Archives several waiting applicants in one press. Each can be undone with batalkan().
     *
     * @param  array{id:string,name:string}  $me
     * @param  array<int,array{lamaran_id:string,berubah:int}>  $calon
     * @return array{dipindah:array<int,string>,gagal:array<int,array{lamaran_id:string,nama:string,alasan:string}>}
     */
    public function keArsip(array $me, array $calon): array
    {
        return $this->pindahkanCalon($calon, function (HrisLamaran $l, int $berubah) use ($me): void {
            $this->pindahTahap($me, $l, ['tahap' => 'DITOLAK', 'alasan' => self::ALASAN_BELUM_COCOK, 'berubah' => $berubah]);
        });
    }

    /**
     * @param  array<int,array{lamaran_id:string,berubah:int}>  $calon
     * @param  callable(HrisLamaran,int):void  $pindah
     * @return array{dipindah:array<int,string>,gagal:array<int,array{lamaran_id:string,nama:string,alasan:string}>}
     */
    private function pindahkanCalon(array $calon, callable $pindah): array
    {
        $rows = HrisLamaran::query()->with('kandidat:id,nama')->whereIn('id', array_column($calon, 'lamaran_id'))->get()->keyBy('id');
        $dipindah = $gagal = [];
        foreach ($calon as $c) {
            $l = $rows->get($c['lamaran_id']);
            try {
                if ($l === null) {
                    throw new HrisError('not_found', 'Lamaran ini sudah tidak ada.', 404);
                }
                if ($l->tahap !== self::PRASELEKSI) {
                    throw new HrisError('validation_failed', 'Sudah tidak ada di Daftar Calon.', 422);
                }
                $pindah($l, (int) $c['berubah']);
                $dipindah[] = (string) $l->id;
            } catch (HrisError $e) {
                $gagal[] = ['lamaran_id' => (string) $c['lamaran_id'], 'nama' => (string) $l?->kandidat?->nama, 'alasan' => $e->getMessage()];
            }
        }

        return ['dipindah' => $dipindah, 'gagal' => $gagal];
    }

    /** Undo a final decision: back to the stage it came from, with a reason. */
    public function batalkan(array $me, HrisLamaran $l, array $in): HrisLamaran
    {
        $alasan = mb_substr(self::s($in['alasan'] ?? ''), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Tulis alasan pembatalan.', 422);
        }

        return DB::connection('core')->transaction(function () use ($me, $l, $in, $alasan) {
            $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
            HrisDivisiService::assertVersion($l->version, $in);
            if ($l->konversi !== 'BELUM') {
                throw new HrisError('sudah_bergabung', 'Lamaran ini sudah dikonversi menjadi karyawan atau Pekerja Harian.', 409);
            }
            if (! in_array($l->tahap, [...self::AKHIR, self::ARSIP], true)) {
                throw new HrisError('validation_failed', 'Hanya keputusan akhir yang bisa dibatalkan.', 422);
            }
            $asal = HrisLamaranRiwayat::query()->where('lamaran_id', $l->id)->where('ke', $l->tahap)
                ->orderByDesc('waktu')->orderByDesc('id')->value('dari');
            $ke = in_array($asal, self::BELUM_SELESAI, true) ? $asal : 'BARU';
            $dari = $l->tahap;
            $l->fill(['tahap' => $ke, 'alasan_tolak' => null, 'alasan_catatan' => '', 'diputus_at' => null])->save();
            $this->riwayat($me, $l, $dari, $ke, 'Batalkan keputusan', $alasan);
            $this->audit->record(self::nama($me), 'lamaran_dibatalkan', 'hris_lamaran', $l->id,
                ['dari' => $dari, 'ke' => $ke]);
            $this->sentuhKandidat($l->kandidat_id);

            return $l->fresh();
        });
    }

    public function ubahLamaran(array $me, HrisLamaran $l, array $in): HrisLamaran
    {
        $cvBaru = is_string($in['cv'] ?? null) && trim($in['cv']) !== ''
            ? $this->cv->unggah($in['cv'], self::s($in['cv_nama'] ?? 'cv'))
            : null;
        $buang = null;
        try {
            $hasil = DB::connection('core')->transaction(function () use ($me, $l, $in, $cvBaru, &$buang) {
                $l = HrisLamaran::query()->lockForUpdate()->findOrFail($l->id);
                HrisDivisiService::assertVersion($l->version, $in);
                $ubah = [];
                if (array_key_exists('catatan', $in)) {
                    $ubah['catatan'] = mb_substr(self::s($in['catatan']), 0, 1000);
                }
                if ($cvBaru !== null || self::ya($in['hapus_cv'] ?? false)) {
                    $buang = $l->cv_path;
                    $ubah += ['cv_path' => $cvBaru['path'] ?? null, 'cv_nama' => $cvBaru['nama'] ?? null,
                        'teks_cv' => $cvBaru['teks'] ?? null];
                }
                if ($ubah !== []) {
                    $l->fill($ubah)->save();
                    $this->audit->record(self::nama($me), 'lamaran_diubah', 'hris_lamaran', $l->id,
                        ['kolom' => array_keys($ubah)]);
                }

                return $l->fresh();
            });
        } catch (\Throwable $e) {
            $this->cv->hapus($cvBaru['path'] ?? null);
            throw $e;
        }
        $this->cv->hapus($buang);

        return $hasil;
    }

    /**
     * Reads the stored PDF and Word CVs again after the reader improved. Text that is
     * already there stays when the new read finds nothing. Version and
     * updated_at are left alone: HR changed nothing.
     *
     * @return array{diperiksa:int,diperbarui:int,tanpa_teks:int}
     */
    public function bacaUlangCv(bool $jalan): array
    {
        $hasil = ['diperiksa' => 0, 'diperbarui' => 0, 'tanpa_teks' => 0];
        $kueri = HrisLamaran::query()->toBase()->whereNotNull('cv_path')->select(['id', 'cv_path', 'teks_cv']);
        foreach ($kueri->lazyById(20, 'id') as $r) {
            $hasil['diperiksa']++;
            $teks = $this->cv->bacaUlang((string) $r->cv_path);
            if ($teks === null) {
                $hasil['tanpa_teks'] += trim((string) $r->teks_cv) === '' ? 1 : 0;

                continue;
            }
            if ($teks === $r->teks_cv) {
                continue;
            }
            $hasil['diperbarui']++;
            if ($jalan) {
                // Same file as the one just read: HR may have replaced the CV meanwhile.
                HrisLamaran::query()->toBase()->where('id', $r->id)->where('cv_path', $r->cv_path)->update(['teks_cv' => $teks]);
            }
        }

        return $hasil;
    }

    public function unduhCv(HrisLamaran $l): BinaryFileResponse
    {
        if ($l->cv_path === null) {
            throw new HrisError('not_found', 'Lamaran ini tidak punya CV.', 404);
        }

        return $this->cv->unduh((string) $l->cv_path, (string) ($l->cv_nama ?: 'cv'));
    }

    private function riwayat(array $me, HrisLamaran $l, string $dari, string $ke, string $alasan, string $catatan): void
    {
        HrisLamaranRiwayat::query()->create([
            'lamaran_id' => $l->id, 'dari' => $dari, 'ke' => $ke,
            'alasan' => mb_substr($alasan, 0, 120), 'catatan' => mb_substr($catatan, 0, 500),
            'oleh' => mb_substr(self::nama($me), 0, 120), 'waktu' => PunchRules::ms(),
        ]);
    }

    // ---------------------------------------------------------------- archive

    /** @return array{0:array<int,array>,1:array} */
    public function daftarKandidat(array $f): array
    {
        $q = HrisKandidat::query();
        if (self::ya($f['arsip'] ?? false)) {
            $q->whereHas('lamaran', fn ($l) => $l->whereIn('tahap', [self::ARSIP, 'DITOLAK', 'MUNDUR']))
                ->whereDoesntHave('lamaran', fn ($l) => $l->whereIn('tahap', [...self::BELUM_SELESAI, 'DITERIMA']));
        }
        $teks = self::s($f['q'] ?? '');
        if ($teks !== '') {
            $digit = preg_replace('/\D/', '', $teks) ?? '';
            if (strlen($digit) >= 8) {
                try {
                    $q->where('hp_hash', NomorHp::hash($teks));
                } catch (HrisError) {
                    $q->whereRaw('1 = 0');
                }
            } else {
                $q->where('nama', 'like', '%'.self::like($teks).'%');
            }
        }
        if (self::s($f['sumber'] ?? '') !== '') {
            $q->where('sumber_awal', strtoupper(self::s($f['sumber'])));
        }
        if (self::s($f['tag'] ?? '') !== '') {
            $q->whereJsonContains('tag', self::s($f['tag']));
        }
        $posisi = self::s($f['posisi'] ?? '');
        $jenis = strtoupper(self::s($f['jenis_kerja'] ?? ''));
        if ($posisi !== '' || $jenis !== '') {
            $q->whereExists(function ($w) use ($posisi, $jenis) {
                $w->selectRaw('1')->from('hris_lamaran')
                    ->join('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id')
                    ->whereColumn('hris_lamaran.kandidat_id', 'hris_kandidat.id');
                if ($posisi !== '') {
                    $w->where('hris_lowongan.posisi', 'like', '%'.self::like($posisi).'%');
                }
                if ($jenis !== '') {
                    $w->where('hris_lowongan.jenis_kerja', $jenis);
                }
            });
        }
        $hasil = strtoupper(self::s($f['hasil'] ?? ''));
        if ($hasil !== '') {
            // Stage of the person's most recent Lamaran.
            $q->whereRaw('(select l.tahap from hris_lamaran l where l.kandidat_id = hris_kandidat.id order by l.created_at desc limit 1) = ?', [$hasil]);
        }
        $dari = PunchRules::tglValid($f['dari'] ?? '');
        $sampai = PunchRules::tglValid($f['sampai'] ?? '');
        if ($dari !== '') {
            $q->where('created_at', '>=', $dari.' 00:00:00');
        }
        if ($sampai !== '') {
            $q->where('created_at', '<=', $sampai.' 23:59:59');
        }
        $total = (clone $q)->count();
        $halaman = max(1, (int) ($f['halaman'] ?? 1));
        $rows = $q->orderByDesc('terakhir_aktif_at')->offset(($halaman - 1) * self::PER_HALAMAN)->limit(self::PER_HALAMAN)->get();
        $jumlah = $rows->isEmpty() ? [] : HrisLamaran::query()->whereIn('kandidat_id', $rows->pluck('id'))
            ->selectRaw('kandidat_id, count(*) as n')->groupBy('kandidat_id')->pluck('n', 'kandidat_id')->all();
        $out = [];
        foreach ($rows as $k) {
            $out[] = $this->bentukKandidat($k, false) + ['jumlah_lamaran' => (int) ($jumlah[$k->id] ?? 0),
                'lamaran_terakhir' => $this->lamaranTerakhir($k->id)];
        }

        return [$out, ['halaman' => $halaman, 'per_halaman' => self::PER_HALAMAN, 'total' => $total]];
    }

    public function detailKandidat(HrisKandidat $k): array
    {
        $lamaran = [];
        foreach (HrisLamaran::query()->where('kandidat_id', $k->id)->orderByDesc('created_at')->get() as $l) {
            $lamaran[] = $this->bentukLamaran($l, HrisLowongan::query()->find($l->lowongan_id));
        }

        return $this->bentukKandidat($k, true) + ['lamaran' => $lamaran];
    }

    public function ubahKandidat(array $me, HrisKandidat $k, array $in): HrisKandidat
    {
        return DB::connection('core')->transaction(function () use ($me, $k, $in) {
            $k = HrisKandidat::query()->lockForUpdate()->findOrFail($k->id);
            HrisDivisiService::assertVersion($k->version, $in);
            $ubah = [];
            if (array_key_exists('nama', $in)) {
                $nama = mb_substr(self::s($in['nama']), 0, 120);
                if ($nama === '') {
                    throw new HrisError('validation_failed', 'Nama kandidat wajib diisi.', 422);
                }
                $ubah['nama'] = $nama;
            }
            if (array_key_exists('hp', $in)) {
                $hp = NomorHp::normal(self::s($in['hp']));
                $ubah['hp'] = $hp;
                $ubah['hp_hash'] = NomorHp::hash($hp);
            }
            if (array_key_exists('email', $in)) {
                $email = self::s($in['email']);
                $ubah['email'] = $email === '' ? null : mb_substr($email, 0, 190);
            }
            if (array_key_exists('domisili', $in)) {
                $d = self::s($in['domisili']);
                $ubah['domisili'] = $d === '' ? null : mb_substr($d, 0, 120);
            }
            if (array_key_exists('catatan', $in)) {
                $ubah['catatan'] = mb_substr(self::s($in['catatan']), 0, 1000);
            }
            if (array_key_exists('tag', $in)) {
                $boleh = (array) $this->settings->get('rekrutmenTag', []);
                $tag = array_values(array_unique(array_map(fn ($t) => self::s($t), (array) $in['tag'])));
                foreach ($tag as $t) {
                    if (! in_array($t, $boleh, true)) {
                        throw new HrisError('validation_failed', 'Tag "'.$t.'" tidak ada di Pengaturan.', 422);
                    }
                }
                $ubah['tag'] = $tag;
            }
            if ($ubah !== []) {
                $k->fill($ubah)->save();
                // Column names only: never the number or its hash.
                $this->audit->record(self::nama($me), 'kandidat_diubah', 'hris_kandidat', $k->id,
                    ['kolom' => array_values(array_diff(array_keys($ubah), ['hp_hash']))]);
            }

            return $k->fresh();
        });
    }

    public function hapusKandidat(array $me, HrisKandidat $k, array $in): void
    {
        $alasan = mb_substr(self::s($in['alasan'] ?? ''), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Tulis alasan penghapusan.', 422);
        }
        HrisDivisiService::assertVersion($k->version, $in);
        if (HrisLamaran::query()->where('kandidat_id', $k->id)->where('konversi', '!=', 'BELUM')->exists()) {
            throw new HrisError('kandidat_sudah_bergabung', 'Kandidat ini sudah menjadi karyawan atau Pekerja Harian. Datanya tidak bisa dihapus dari Arsip.', 409);
        }
        $this->hapusTuntas($k);
        $this->audit->record(self::nama($me), 'kandidat_dihapus', 'hris_kandidat', $k->id, ['alasan' => $alasan]);
    }

    /** Files first, then rows; history rows go with their Lamaran (cascade). */
    private function hapusTuntas(HrisKandidat $k): void
    {
        $berkas = DB::connection('core')->transaction(function () use ($k) {
            $lamaran = HrisLamaran::query()->where('kandidat_id', $k->id)->lockForUpdate()->get();
            $berkas = $lamaran->pluck('cv_path')->filter()->all();
            HrisLamaran::query()->where('kandidat_id', $k->id)->delete();
            HrisKandidat::query()->whereKey($k->id)->delete();

            return $berkas;
        });
        foreach ($berkas as $p) {
            $this->cv->hapus((string) $p);
        }
    }

    // ---------------------------------------------------------------- retention

    /** A person with a running Lamaran is never due; otherwise last activity + N months. */
    public function hitungRetensi(HrisKandidat $k): void
    {
        $lamaran = HrisLamaran::query()->where('kandidat_id', $k->id);
        if ($lamaran->where('konversi', '!=', 'BELUM')->exists()) {
            if ($k->hapus_setelah !== null) {
                $k->fill(['hapus_setelah' => null])->save();
            }

            return;
        }
        $aktif = HrisLamaran::query()->where('kandidat_id', $k->id)->whereIn('tahap', self::BELUM_SELESAI)->exists();
        if ($aktif) {
            if ($k->hapus_setelah !== null) {
                $k->fill(['hapus_setelah' => null])->save();
            }

            return;
        }
        $terakhir = max((int) $k->terakhir_aktif_at,
            (int) HrisLamaran::query()->where('kandidat_id', $k->id)->max('diputus_at'));
        $dasar = PunchRules::tglWib($terakhir > 0 ? $terakhir : PunchRules::ms());
        // Website applicants who declined "keep my data" (their latest answer) are due as soon as nothing is running.
        $tanpaSimpan = HrisKarirPersetujuan::query()->where('kandidat_id', $k->id)->where('jenis', 'SIMPAN')
            ->orderByDesc('waktu')->orderByDesc('id')->value('setuju');
        $bulan = max(1, (int) $this->settings->get('rekrutmenRetensiBulan', 12));
        $tgl = $tanpaSimpan !== null && ! $tanpaSimpan ? $dasar : HrisBalanceService::tambahBulan($dasar, $bulan);
        if ($k->hapus_setelah?->format('Y-m-d') !== $tgl) {
            $k->fill(['hapus_setelah' => $tgl])->save();
        }
    }

    private function sentuhKandidat(string $kandidatId): void
    {
        $k = HrisKandidat::query()->find($kandidatId);
        if ($k) {
            $this->hitungRetensi($k);
        }
    }

    /** Daily job (hris:harian): delete people past their date with nothing running. */
    public function hapusKedaluwarsa(string $today): int
    {
        $n = 0;
        $calon = HrisKandidat::query()->whereNotNull('hapus_setelah')->where('hapus_setelah', '<', $today)->get();
        foreach ($calon as $k) {
            if (HrisLamaran::query()->where('kandidat_id', $k->id)->where(fn ($q) => $q->whereIn('tahap', self::BELUM_SELESAI)->orWhere('konversi', '!=', 'BELUM'))->exists()) {
                continue;
            }
            $this->hapusTuntas($k);
            $this->audit->record('scheduler', 'kandidat_dihapus', 'hris_kandidat', $k->id, ['otomatis' => true]);
            $n++;
        }

        return $n;
    }

    // ---------------------------------------------------------------- vacancy hooks

    /** Called inside the close-vacancy transaction when HR ticks "tolak sisa". */
    public function tolakSisa(array $me, HrisLowongan $low): int
    {
        $n = 0;
        foreach (HrisLamaran::query()->where('lowongan_id', $low->id)->whereIn('tahap', self::BELUM_SELESAI)->lockForUpdate()->get() as $l) {
            $dari = $l->tahap;
            $ke = $dari === self::PRASELEKSI ? self::ARSIP : 'DITOLAK';
            $l->fill(['tahap' => $ke, 'alasan_tolak' => self::ALASAN_KUOTA, 'alasan_catatan' => '',
                'diputus_at' => PunchRules::ms()])->save();
            $this->riwayat($me, $l, $dari, $ke, self::ALASAN_KUOTA, 'Lowongan ditutup');
            $this->sentuhKandidat($l->kandidat_id);
            $n++;
        }
        if ($n > 0) {
            $this->audit->record(self::nama($me), 'lamaran_tolak_sisa', 'hris_lowongan', $low->id, ['jumlah' => $n]);
        }

        return $n;
    }

    /** Website applicants waiting for HR to select them for the pipeline. */
    public static function jumlahWebsiteBaru(): int
    {
        return HrisLamaran::query()->where('sumber', 'WEBSITE')->where('tahap', self::PRASELEKSI)->count();
    }

    /** @return array<string,int> count per stage for one vacancy */
    public function hitungPerTahap(string $lowonganId): array
    {
        $out = array_fill_keys(self::SEMUA, 0);
        foreach (HrisLamaran::query()->where('lowongan_id', $lowonganId)->whereIn('tahap', self::SEMUA)
            ->selectRaw('tahap, count(*) as n')->groupBy('tahap')->get() as $r) {
            $out[(string) $r->tahap] = (int) $r->n;
        }

        return $out;
    }

    /** Applicants of a Lowongan still on Daftar Calon, not in the Pipeline yet. */
    public function hitungMenunggu(string $lowonganId): int
    {
        return HrisLamaran::query()->where('lowongan_id', $lowonganId)->where('tahap', self::PRASELEKSI)->count();
    }

    /**
     * When the request's last needed candidate accepted, and when the last
     * person started. Feeds the "lama proses" split of the request.
     *
     * @return array{hr_selesai:?int,mulai_selesai:?int}
     */
    public function waktuPemenuhan(HrisLowongan $low): array
    {
        $jumlah = max(1, (int) $low->jumlah);
        $diterima = HrisLamaranRiwayat::query()
            ->join('hris_lamaran', 'hris_lamaran.id', '=', 'hris_lamaran_riwayat.lamaran_id')
            ->where('hris_lamaran.lowongan_id', $low->id)->where('hris_lamaran.tahap', 'DITERIMA')
            ->where('hris_lamaran_riwayat.ke', 'DITERIMA')
            ->selectRaw('hris_lamaran_riwayat.lamaran_id as lid, max(hris_lamaran_riwayat.waktu) as w')
            ->groupBy('hris_lamaran_riwayat.lamaran_id')->orderBy('w')->get();
        if ($diterima->count() < $jumlah) {
            return ['hr_selesai' => null, 'mulai_selesai' => null];
        }
        $hrSelesai = (int) $diterima[$jumlah - 1]->w;

        $mulai = HrisLamaran::query()->where('hris_lamaran.lowongan_id', $low->id)->where('hris_lamaran.tahap', 'DITERIMA')
            ->where('hris_lamaran.konversi', 'SELESAI')
            ->join('hris_penawaran', function ($join) {
                $join->on('hris_penawaran.lamaran_id', '=', 'hris_lamaran.id')->where('hris_penawaran.jawaban', 'DITERIMA');
            })->pluck('hris_penawaran.tanggal_mulai')->map(fn ($t) => (string) $t)->sort()->values();
        $mulaiSelesai = null;
        if ($mulai->count() >= $jumlah) {
            $tgl = (string) $mulai[$jumlah - 1];
            $ms = (int) (new \DateTimeImmutable($tgl.' 23:59:59', new \DateTimeZone('Asia/Jakarta')))->format('U') * 1000;
            $mulaiSelesai = $ms <= PunchRules::ms() ? $ms : null;
        }

        return ['hr_selesai' => $hrSelesai, 'mulai_selesai' => $mulaiSelesai];
    }

    /**
     * What a Kepala Divisi may see about their request: a label and two
     * numbers. No names, stages or cost.
     *
     * @return array{label:string,terisi:int,jumlah:int,mulai_kerja:?string}
     */
    public function pemenuhan(?HrisLowongan $low): array
    {
        if (! $low) {
            return ['label' => 'SEDANG_DICARI', 'terisi' => 0, 'jumlah' => 0, 'mulai_kerja' => null];
        }
        $jumlah = (int) $low->jumlah;
        $terisi = HrisLamaran::query()->where('lowongan_id', $low->id)->where('tahap', 'DITERIMA')->count();
        $label = match (true) {
            $jumlah > 0 && $terisi >= $jumlah => 'TERPENUHI',
            $low->status === 'TUTUP' => 'DITUTUP',
            $terisi > 0 => 'TERISI',
            default => 'SEDANG_DICARI',
        };

        $mulai = HrisLamaran::query()->where('lowongan_id', $low->id)->where('tahap', 'DITERIMA')
            ->where('konversi', 'SELESAI')->join('hris_penawaran', function ($join) {
                $join->on('hris_penawaran.lamaran_id', '=', 'hris_lamaran.id')->where('hris_penawaran.jawaban', 'DITERIMA');
            })->min('hris_penawaran.tanggal_mulai');

        return ['label' => $label, 'terisi' => $terisi, 'jumlah' => $jumlah,
            'mulai_kerja' => $mulai === null ? null : (string) $mulai];
    }
}
