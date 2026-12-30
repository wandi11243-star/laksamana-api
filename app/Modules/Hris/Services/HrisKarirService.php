<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisKarirPersetujuan;
use App\Modules\Hris\Models\HrisKarirUndangan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLamaranRiwayat;
use App\Modules\Hris\Models\HrisLowongan;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * Public career website (recruitment Phase 4, plan 2026-11-21). Everything the
 * website may read or send, without a login.
 *
 * Rules that hold for every method here:
 *  - A public answer is built by bentukLowonganPublik(), never by the HR
 *    bentukLowongan(): cost, headcount, internal criteria and applicant counts
 *    must not be reachable from this file.
 *  - The public path never looks up or reveals an existing Kandidat. A phone
 *    number that already exists only sets `nomor_sama` on the new Lamaran,
 *    which HR sees.
 *  - Callers run without a User; the audit actor is the fixed label "Website".
 */
final class HrisKarirService
{
    public const WAKTU = ['PAGI', 'SORE', 'MALAM', 'BERGANTIAN'];

    public const JENIS = ['KARYAWAN', 'PEKERJA_HARIAN'];

    /** How long the applicant has worked in this field, as a one-tap choice. */
    public const PENGALAMAN = ['BELUM', 'KURANG_1', 'SATU_TIGA', 'LEBIH_3'];

    /** When a KARYAWAN applicant can start. Older free text (≤200) is still accepted and stored as typed. */
    public const KESIAPAN = ['SEGERA', 'SEMINGGU', 'DUA_MINGGU', 'BULAN_DEPAN'];

    public const HARI = ['SEN', 'SEL', 'RAB', 'KAM', 'JUM', 'SAB', 'MIN'];

    public const SHIFT = ['PAGI', 'SORE', 'MALAM'];

    /** Failed status lookups an address may make per hour before it is told to wait. */
    private const MAKS_STATUS_GAGAL = 10;

    private const AKTOR = 'Website';

    /** A form submitted faster than this (ms) was not filled in by a person. */
    private const MIN_ISI_MS = 3000;

    private const BUKTI_HURUF = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const PESAN_STATUS = 'Nomor bukti atau nomor WhatsApp tidak cocok.';

    private const PESAN_UNDANGAN = 'Link undangan ini sudah tidak berlaku. Hubungi HR Laksamana Muda bila Anda merasa ini keliru.';

    public function __construct(
        private readonly HrisSettingsService $settings,
        private readonly CvBerkas $cv,
        private readonly HrisAuditService $audit,
        private readonly HrisLamaranService $lamaran,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    // ---------------------------------------------------------------- read

    /** Whether a published Lowongan still takes applications today (WIB). */
    public static function terbuka(HrisLowongan $l): bool
    {
        if ($l->status !== 'BUKA' || $l->terbit_at === null) {
            return false;
        }

        return $l->tutup_tgl === null || $l->tutup_tgl->format('Y-m-d') >= self::hariIni();
    }

    private static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    /** Published, BUKA and not past `tutup_tgl`; the date is checked here because the cPanel cron is not reliable. */
    private function dasarTerbuka()
    {
        return HrisLowongan::query()->where('status', 'BUKA')->whereNotNull('terbit_at')->whereNotNull('slug')
            ->where(fn ($q) => $q->whereNull('tutup_tgl')->orWhere('tutup_tgl', '>=', self::hariIni()));
    }

    /** @param  array<int,string>  $kode */
    private function divisiMap(array $kode): array
    {
        $kode = array_values(array_unique(array_filter($kode)));

        return $kode === [] ? [] : HrisDivisi::withTrashed()->whereIn('kode', $kode)->get()->keyBy('kode')->all();
    }

    /** @return array<int,string> */
    private static function daftarParam(mixed $v): array
    {
        $item = is_array($v) ? $v : explode(',', (string) $v);
        $out = [];
        foreach ($item as $x) {
            $x = mb_strtoupper(self::s($x));
            if ($x !== '' && ! in_array($x, $out, true)) {
                $out[] = $x;
            }
        }

        return $out;
    }

    /** @param  array{q?:mixed,divisi?:mixed,jenis?:mixed,waktu?:mixed}  $in */
    public function daftar(array $in): array
    {
        $semua = $this->dasarTerbuka()->where('tampil', 'WEBSITE')->get();
        $peta = $this->divisiMap($semua->pluck('divisi')->all());
        $nama = fn (HrisLowongan $l): string => (string) ($peta[$l->divisi]->nama ?? $l->divisi);

        $q = mb_strtolower(mb_substr(self::s($in['q'] ?? ''), 0, 80));
        $fDivisi = self::daftarParam($in['divisi'] ?? '');
        $fJenis = self::daftarParam($in['jenis'] ?? '');
        $fWaktu = self::daftarParam($in['waktu'] ?? '');

        $cocok = $semua->filter(function (HrisLowongan $l) use ($q, $fDivisi, $fJenis, $fWaktu, $nama) {
            if ($q !== '' && ! str_contains(mb_strtolower($l->posisi), $q) && ! str_contains(mb_strtolower($nama($l)), $q)) {
                return false;
            }
            if ($fDivisi !== [] && ! in_array(mb_strtoupper((string) $l->divisi), $fDivisi, true)) {
                return false;
            }
            if ($fJenis !== [] && ! in_array($l->jenis_kerja, $fJenis, true)) {
                return false;
            }

            return $fWaktu === [] || array_intersect($fWaktu, (array) ($l->waktu_kerja ?? [])) !== [];
        });

        $grup = [];
        foreach ($cocok->sortByDesc(fn (HrisLowongan $l) => $l->terbit_at?->getTimestamp() ?? 0) as $l) {
            $grup[$l->divisi][] = ['slug' => $l->slug, 'posisi' => $l->posisi, 'jenis_kerja' => $l->jenis_kerja,
                'waktu_kerja' => array_values((array) ($l->waktu_kerja ?? [])), 'usia_min' => $l->usia_min === null ? null : (int) $l->usia_min,
                'tutup_tgl' => $l->tutup_tgl?->format('Y-m-d')];
        }
        $divisi = [];
        foreach ($grup as $kode => $baris) {
            $d = $peta[$kode] ?? null;
            $divisi[] = ['kode' => (string) $kode, 'nama' => (string) ($d->nama ?? $kode), 'ringkas' => $d?->karir_ringkas ?: null,
                'lowongan' => $baris, '_urut' => [(int) ($d->urutan ?? 9999), (string) ($d->nama ?? $kode)]];
        }
        usort($divisi, fn (array $a, array $b) => $a['_urut'] <=> $b['_urut']);
        $divisi = array_map(fn (array $d) => array_diff_key($d, ['_urut' => 1]), $divisi);

        // Sidebar options come from everything published, so ticking a filter never hides the other choices.
        $opsiDivisi = [];
        foreach ($semua->groupBy('divisi') as $kode => $isi) {
            $d = $peta[$kode] ?? null;
            $opsiDivisi[] = ['kode' => (string) $kode, 'nama' => (string) ($d->nama ?? $kode), 'jumlah' => $isi->count(),
                '_urut' => [(int) ($d->urutan ?? 9999), (string) ($d->nama ?? $kode)]];
        }
        usort($opsiDivisi, fn (array $a, array $b) => $a['_urut'] <=> $b['_urut']);
        $opsiDivisi = array_map(fn (array $d) => array_diff_key($d, ['_urut' => 1]), $opsiDivisi);
        $ada = fn (array $urut, callable $nilai) => array_values(array_filter($urut, fn (string $x) => $semua->contains(fn (HrisLowongan $l) => $nilai($l, $x))));

        return [
            'jumlah' => $cocok->count(),
            'divisi' => $divisi,
            'filter' => [
                'divisi' => $opsiDivisi,
                'jenis' => $ada(self::JENIS, fn (HrisLowongan $l, string $x) => $l->jenis_kerja === $x),
                'waktu' => $ada(self::WAKTU, fn (HrisLowongan $l, string $x) => in_array($x, (array) ($l->waktu_kerja ?? []), true)),
            ],
            'instagram' => self::s($this->settings->get('karirInstagram', '')),
            'pool_dw' => $this->poolDw(),
        ];
    }

    /**
     * The Pekerja Harian sign-up vacancy HR picked (`karirPoolDw`), as the slug
     * the website can open. Null while it is unset, closed, past its date or
     * not a Pekerja Harian vacancy any more.
     *
     * @return array{slug:string,posisi:string}|null
     */
    private function poolDw(): ?array
    {
        // Read fresh: a long-lived instance must not serve a pool HR just cleared.
        $this->settings->lupakan();
        $id = $this->settings->get('karirPoolDw');
        $id = is_array($id) ? ($id['lowongan_id'] ?? null) : $id;
        if (! is_string($id) || $id === '') {
            return null;
        }
        $l = $this->dasarTerbuka()->where('id', $id)->where('jenis_kerja', 'PEKERJA_HARIAN')->first();
        if (! $l) {
            return null;
        }

        return ['slug' => $l->tampil === 'LINK' && $l->kode_link ? $l->slug.'-'.$l->kode_link : (string) $l->slug, 'posisi' => (string) $l->posisi];
    }

    /** `{slug}` for a WEBSITE Lowongan, `{slug}-{kode_link}` for any published one; closed ones still resolve. */
    private function cari(string $param): ?HrisLowongan
    {
        $param = mb_strtolower(self::s($param));
        if ($param === '' || mb_strlen($param) > 160 || preg_match('/^[a-z0-9-]+$/', $param) !== 1) {
            return null;
        }
        $terbit = fn () => HrisLowongan::query()->whereNotNull('terbit_at')->whereNotNull('slug')->where('status', '!=', 'DRAF');

        return $terbit()->where('tampil', 'WEBSITE')->where('slug', $param)->first()
            ?? $terbit()->whereNotNull('kode_link')->whereRaw("concat(slug, '-', kode_link) = ?", [$param])->first();
    }

    public function detail(string $param): array
    {
        $l = $this->cari($param);
        if (! $l) {
            throw new HrisError('not_found', 'Lowongan tidak ditemukan.', 404);
        }

        return $this->bentukLowonganPublik($l);
    }

    /**
     * The ONLY shape a visitor sees of a Lowongan: copy, labels and dates.
     * Never id, cost, headcount, `kriteria`, `deskripsi`, applicant counts.
     */
    public function bentukLowonganPublik(HrisLowongan $l): array
    {
        $d = HrisDivisi::withTrashed()->where('kode', $l->divisi)->first();

        return [
            'slug' => $l->slug,
            'posisi' => $l->posisi,
            'jenis_kerja' => $l->jenis_kerja,
            'divisi' => ['kode' => (string) $l->divisi, 'nama' => (string) ($d->nama ?? $l->divisi),
                'ringkas' => $d?->karir_ringkas ?: null, 'deskripsi' => $d?->karir_deskripsi ?: null],
            'tentang_peran' => $l->tentang_peran ?: null,
            'tanggung_jawab' => $l->tanggung_jawab ?: null,
            'kualifikasi' => $l->kualifikasi_publik ?: null,
            'waktu_kerja' => array_values((array) ($l->waktu_kerja ?? [])),
            'usia_min' => $l->usia_min === null ? null : (int) $l->usia_min,
            'tutup_tgl' => $l->tutup_tgl?->format('Y-m-d'),
            'terbit_at' => $l->terbit_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'terbuka' => self::terbuka($l),
            'hanya_link' => $l->tampil === 'LINK',
        ];
    }

    /** @return array{versi:int,rekrutmen:string,simpan:string,kontak_hr:string} */
    public function persetujuan(): array
    {
        $p = (array) $this->settings->get('karirPersetujuan', []);

        return ['versi' => (int) ($p['versi'] ?? 1), 'rekrutmen' => (string) ($p['rekrutmen'] ?? ''),
            'simpan' => (string) ($p['simpan'] ?? ''), 'kontak_hr' => self::s($this->settings->get('karirKontakHr', ''))];
    }

    // ---------------------------------------------------------------- apply

    /**
     * POST /karir/lamaran. Returns the HTTP status with the body: 201 for a new
     * Lamaran (and for a silently dropped bot), 200 for a repeated `kunci`.
     *
     * @return array{status:int,data:array{nomor_bukti:string,posisi:string,waktu:string}}
     */
    public function kirimLamaran(array $in, ?UploadedFile $cv, string $ipHash): array
    {
        if ($this->tampaknyaBot($in)) {
            $l = $this->cari(self::s($in['slug'] ?? ''));

            return ['status' => 201, 'data' => ['nomor_bukti' => $this->kodeBukti(), 'posisi' => (string) ($l->posisi ?? ''),
                'waktu' => gmdate('Y-m-d\TH:i:s\Z')]];
        }
        $kunci = $this->kunci($in);
        if ($ada = HrisLamaran::query()->where('kunci_kirim', $kunci)->first()) {
            return ['status' => 200, 'data' => $this->bukti($ada)];
        }

        $low = $this->cari(self::s($in['slug'] ?? ''));
        if (! $low) {
            throw new HrisError('not_found', 'Lowongan tidak ditemukan.', 404);
        }
        if (! self::terbuka($low)) {
            throw new HrisError('lowongan_tutup', 'Lowongan ini sudah ditutup.', 409);
        }
        $d = $this->validasi($in, $cv, 'LAMAR', (string) $low->jenis_kerja);
        $this->cekVersi($in);

        $berkas = $cv ? $this->cv->simpan($cv) : null;
        try {
            $hasil = DB::connection('core')->transaction(function () use ($low, $d, $berkas, $kunci, $ipHash) {
                $low = HrisLowongan::query()->lockForUpdate()->findOrFail($low->id);
                if (! self::terbuka($low)) {
                    throw new HrisError('lowongan_tutup', 'Lowongan ini sudah ditutup.', 409);
                }
                $hash = NomorHp::hash($d['hp']);
                $sama = HrisKandidat::query()->where('hp_hash', $hash)->exists();
                $k = HrisKandidat::query()->create([
                    'nama' => $d['nama'], 'hp' => $d['hp'], 'hp_hash' => $hash,
                    'email' => $d['email'] === null ? null : mb_substr($d['email'], 0, 190),
                    'domisili' => $d['domisili'], 'catatan' => '', 'tag' => [],
                    'sumber_awal' => 'WEBSITE', 'terakhir_aktif_at' => PunchRules::ms(),
                ]);
                $l = $this->buatLamaran($k, $low, $d, $berkas, $kunci, $sama, null);
                $this->catatPersetujuan($l, $k->id, $d, $berkas['sha256'] ?? null, $ipHash);
                $this->audit->record(self::AKTOR, 'lamaran_website', 'hris_lamaran', $l->id,
                    ['lowongan_id' => $low->id, 'kandidat_id' => $k->id, 'ada_cv' => $berkas !== null, 'nomor_sama' => $sama,
                        'asal' => $d['dari'], 'versi_persetujuan' => $d['versi']]);

                return $this->bukti($l, $low);
            });
        } catch (\Throwable $e) {
            $this->cv->hapus($berkas['path'] ?? null);
            // Two taps of "Kirim" racing each other: the loser reads the winner's answer.
            if ($e instanceof UniqueConstraintViolationException
                && ($ada = HrisLamaran::query()->where('kunci_kirim', $kunci)->first())) {
                return ['status' => 200, 'data' => $this->bukti($ada)];
            }
            throw $e;
        }

        return ['status' => 201, 'data' => $hasil];
    }

    private function tampaknyaBot(array $in): bool
    {
        if (self::s($in['situs'] ?? '') !== '') {
            return true;
        }
        $mulai = $in['mulai_ms'] ?? null;

        return is_numeric($mulai) && abs(PunchRules::ms() - (int) $mulai) < self::MIN_ISI_MS;
    }

    private function kunci(array $in): string
    {
        $kunci = self::s($in['kunci'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $kunci) !== 1) {
            throw $this->galat(['kunci' => 'Muat ulang halaman ini, lalu kirim lagi.']);
        }

        return $kunci;
    }

    private function bukti(HrisLamaran $l, ?HrisLowongan $low = null): array
    {
        $low ??= HrisLowongan::query()->find($l->formulir['lowongan_asal_id'] ?? $l->lowongan_id);

        return ['nomor_bukti' => (string) $l->nomor_bukti, 'posisi' => (string) ($low->posisi ?? ''),
            'waktu' => $l->created_at->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    private function kodeBukti(): string
    {
        $kode = '';
        for ($i = 0; $i < 6; $i++) {
            $kode .= self::BUKTI_HURUF[random_int(0, strlen(self::BUKTI_HURUF) - 1)];
        }

        return 'LM-'.$kode;
    }

    private function kodeBuktiBaru(): string
    {
        do {
            $kode = $this->kodeBukti();
        } while (HrisLamaran::query()->where('nomor_bukti', $kode)->exists());

        return $kode;
    }

    private function galat(array $fields): HrisError
    {
        return new HrisError('validation_failed', 'Ada isian yang perlu diperbaiki.', 422, ['fields' => $fields]);
    }

    /** The consent version a form was filled against must still be the active one. */
    private function cekVersi(array $in): void
    {
        $aktif = $this->persetujuan();
        if ((int) ($in['versi_persetujuan'] ?? 0) !== $aktif['versi']) {
            throw new HrisError('persetujuan_berubah', 'Teks persetujuan baru saja diperbarui. Baca lagi, lalu kirim ulang.', 409, $aktif);
        }
    }

    /**
     * Field rules, in the candidate's language, one message per field.
     *
     * @param  'LAMAR'|'LAMAR_UNDANGAN'|'LENGKAPI'  $mode  LAMAR also asks for name and phone
     * @return array<string,mixed> the cleaned values
     */
    private function validasi(array $in, ?UploadedFile $cv, string $mode, string $jenisKerja): array
    {
        $rules = [
            'kunci' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'versi_persetujuan' => ['required', 'integer'],
            'setuju_rekrutmen' => ['accepted'],
            'setuju_simpan' => ['nullable', 'in:0,1,true,false,on,off'],
        ];
        $rules['pengalaman'] = ['nullable', 'string', 'max:1000'];
        $rules['pengalaman_lama'] = [$mode === 'LENGKAPI' ? 'nullable' : 'required', 'string', 'in:'.implode(',', self::PENGALAMAN)];
        if ($mode !== 'LENGKAPI') {
            $rules += ['domisili' => ['required', 'string', 'max:120'], 'email' => ['nullable', 'email', 'max:190']];
            if ($jenisKerja === 'PEKERJA_HARIAN') {
                $rules['ketersediaan'] = ['nullable', 'string', 'max:300'];
            } else {
                $rules['kesiapan'] = ['required', 'string', 'max:200'];
            }
        }
        if ($mode === 'LAMAR') {
            $rules += ['nama' => ['required', 'string', 'max:120'], 'hp' => ['required', 'string', 'max:32']];
        }
        if ($mode === 'LAMAR_UNDANGAN') {
            $rules['kontak_baru'] = ['nullable', 'string', 'max:200'];
        }
        $v = Validator::make($in, $rules, [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max huruf.',
            'email' => 'Format email belum benar.',
            'accepted' => 'Centang persetujuan ini agar lamaran bisa dikirim.',
            'kunci.required' => 'Muat ulang halaman ini, lalu kirim lagi.',
            'kunci.min' => 'Muat ulang halaman ini, lalu kirim lagi.',
            'kunci.regex' => 'Muat ulang halaman ini, lalu kirim lagi.',
            'kunci.max' => 'Muat ulang halaman ini, lalu kirim lagi.',
            'versi_persetujuan.integer' => 'Muat ulang halaman ini, lalu kirim lagi.',
            'setuju_simpan.in' => 'Pilihan simpan data tidak dikenal.',
            'pengalaman_lama.in' => 'Pilih salah satu pilihan lama pengalaman yang tersedia.',
        ], [
            'nama' => 'Nama', 'hp' => 'Nomor WhatsApp', 'domisili' => 'Domisili', 'email' => 'Email', 'pengalaman' => 'Cerita pengalaman',
            'pengalaman_lama' => 'Lama pengalaman', 'kesiapan' => 'Kesiapan mulai kerja', 'ketersediaan' => 'Catatan ketersediaan',
            'kontak_baru' => 'Kontak baru',
            'kunci' => 'Kunci', 'versi_persetujuan' => 'Versi persetujuan',
        ]);
        $fields = [];
        foreach ($v->errors()->messages() as $kolom => $pesan) {
            $fields[$kolom] = (string) $pesan[0];
        }
        $hp = '';
        if ($mode === 'LAMAR' && ! isset($fields['hp'])) {
            try {
                $hp = NomorHp::normal(self::s($in['hp'] ?? ''));
            } catch (HrisError) {
                $fields['hp'] = 'Nomor WhatsApp belum benar. Contoh: 081234567890.';
            }
        }
        $slot = [];
        if ($mode !== 'LENGKAPI' && $jenisKerja === 'PEKERJA_HARIAN') {
            try {
                $slot = self::slotKetersediaan($in['ketersediaan_slot'] ?? null);
            } catch (HrisError $e) {
                $fields['ketersediaan_slot'] = $e->getMessage();
            }
        }
        if ($cv !== null && ($salah = CvBerkas::periksa($cv)) !== null) {
            $fields['cv'] = $salah;
        }
        if ($fields !== []) {
            throw $this->galat($fields);
        }

        $dari = (string) preg_replace('/[^a-z0-9_-]+/', '', mb_strtolower(self::s($in['dari'] ?? '')));
        $email = self::s($in['email'] ?? '');

        return [
            'nama' => mb_substr(self::s($in['nama'] ?? ''), 0, 120), 'hp' => $hp,
            'domisili' => self::s($in['domisili'] ?? '') === '' ? null : self::s($in['domisili']),
            'email' => $email === '' ? null : $email,
            'pengalaman' => self::s($in['pengalaman'] ?? ''), 'pengalaman_lama' => self::s($in['pengalaman_lama'] ?? ''),
            'kesiapan' => self::s($in['kesiapan'] ?? ''), 'ketersediaan' => self::s($in['ketersediaan'] ?? ''), 'ketersediaan_slot' => $slot,
            'kontak_baru' => self::s($in['kontak_baru'] ?? ''),
            'simpan' => filter_var($in['setuju_simpan'] ?? false, FILTER_VALIDATE_BOOL),
            'versi' => (int) $in['versi_persetujuan'],
            'dari' => $dari === '' ? null : substr($dari, 0, 30),
            'jenis_kerja' => $jenisKerja,
        ];
    }

    /**
     * `ketersediaan_slot` arrives as a repeated field or one comma-separated
     * string. Each value is `{HARI}_{SHIFT}`; duplicates go, the order is
     * fixed (day, then shift) so HR always reads the same grid.
     *
     * @return array<int,string>
     */
    public static function slotKetersediaan(mixed $v): array
    {
        $item = is_array($v) ? $v : (is_string($v) ? explode(',', $v) : []);
        $ada = [];
        foreach ($item as $x) {
            $x = mb_strtoupper(self::s($x));
            if ($x === '') {
                continue;
            }
            [$hari, $shift] = array_pad(explode('_', $x, 2), 2, '');
            if (! in_array($hari, self::HARI, true) || ! in_array($shift, self::SHIFT, true)) {
                throw new HrisError('validation_failed', 'Ada pilihan hari atau shift yang tidak dikenal. Pilih ulang ketersediaanmu.', 422);
            }
            $ada[$x] = [array_search($hari, self::HARI, true), array_search($shift, self::SHIFT, true)];
        }
        if ($ada === []) {
            throw new HrisError('validation_failed', 'Ketersediaan hari dan jam wajib diisi. Pilih minimal satu.', 422);
        }
        uasort($ada, fn (array $a, array $b) => $a <=> $b);

        return array_keys($ada);
    }

    /** The answers as typed, kept as a snapshot next to the Lamaran. */
    private function formulir(array $d, bool $denganKontak): array
    {
        $f = ['pengalaman_lama' => $d['pengalaman_lama'], 'pengalaman' => $d['pengalaman'] === '' ? null : $d['pengalaman'],
            'domisili' => $d['domisili']];
        if ($d['jenis_kerja'] === 'PEKERJA_HARIAN') {
            $f['ketersediaan_slot'] = $d['ketersediaan_slot'];
            $f['ketersediaan'] = $d['ketersediaan'] === '' ? null : $d['ketersediaan'];
        } else {
            $f['kesiapan'] = $d['kesiapan'];
        }
        if ($d['email'] !== null) {
            $f['email'] = $d['email'];
        }
        if ($denganKontak && $d['kontak_baru'] !== '') {
            $f['kontak_baru'] = $d['kontak_baru'];
        }

        return $f;
    }

    private function buatLamaran(HrisKandidat $k, HrisLowongan $low, array $d, ?array $berkas, ?string $kunci, bool $nomorSama, ?string $undanganId): HrisLamaran
    {
        $tahap = $undanganId === null ? HrisLamaranService::PRASELEKSI : 'BARU';
        $l = HrisLamaran::query()->create([
            'kandidat_id' => $k->id, 'lowongan_id' => $low->id, 'tahap' => $tahap, 'sumber' => 'WEBSITE', 'catatan' => '',
            'cv_path' => $berkas['path'] ?? null, 'cv_nama' => $berkas['nama'] ?? null, 'teks_cv' => $berkas['teks'] ?? null,
            'asal' => $d['dari'], 'undangan_id' => $undanganId, 'formulir' => $this->formulir($d, $undanganId !== null),
            'kunci_kirim' => $kunci, 'nomor_sama' => $nomorSama, 'nomor_bukti' => $this->kodeBuktiBaru(),
        ]);
        HrisLamaranRiwayat::query()->create(['lamaran_id' => $l->id, 'dari' => '', 'ke' => $tahap, 'alasan' => '',
            'catatan' => 'Lamaran dari website karir', 'oleh' => self::AKTOR, 'waktu' => PunchRules::ms()]);

        return $l;
    }

    /** Two append-only rows with the exact wording shown: the recruitment consent, and the keep-my-data choice. */
    private function catatPersetujuan(HrisLamaran $l, string $kandidatId, array $d, ?string $sha, string $ipHash): void
    {
        $aktif = $this->persetujuan();
        $waktu = PunchRules::ms();
        foreach ([['REKRUTMEN', $aktif['rekrutmen'], true], ['SIMPAN', $aktif['simpan'], (bool) $d['simpan']]] as [$jenis, $teks, $setuju]) {
            HrisKarirPersetujuan::query()->create(['lamaran_id' => $l->id, 'kandidat_id' => $kandidatId, 'jenis' => $jenis,
                'versi' => $d['versi'], 'teks' => $teks, 'setuju' => $setuju, 'cv_sha256' => $sha, 'waktu' => $waktu, 'ip_hash' => $ipHash]);
        }
    }

    // ---------------------------------------------------------------- status

    /**
     * POST /karir/status: the applicant's own receipt number plus the phone
     * number they applied with. Every miss answers the same 404, and failed
     * guesses are counted per caller so a number cannot be tried out.
     * Never reveals the outcome (accepted or rejected), a name or HR's notes.
     *
     * @return array{nomor_bukti:string,posisi:string,dikirim:string,status:string,keterangan:string}
     */
    public function status(array $in, string $ipHash): array
    {
        $batas = 'karir-status-gagal:'.$ipHash;
        if (RateLimiter::tooManyAttempts($batas, self::MAKS_STATUS_GAGAL)) {
            throw new HrisError('terlalu_sering', 'Terlalu banyak percobaan yang tidak cocok. Coba lagi dalam satu jam.', 429);
        }
        $bukti = (string) preg_replace('/\s+/', '', mb_strtoupper(self::s($in['nomor_bukti'] ?? '')));
        if (preg_match('/^[A-Z0-9]{6}$/', $bukti) === 1) {
            $bukti = 'LM-'.$bukti;
        }
        try {
            $hash = NomorHp::hash(self::s($in['hp'] ?? ''));
        } catch (HrisError) {
            $hash = null;
        }
        $l = $bukti !== '' && $hash !== null ? HrisLamaran::query()->where('nomor_bukti', $bukti)->first() : null;
        $k = $l ? HrisKandidat::query()->find($l->kandidat_id) : null;
        if (! $l || ! $k || ! hash_equals((string) $k->hp_hash, (string) $hash)) {
            RateLimiter::hit($batas, 3600);
            throw new HrisError('tidak_ditemukan', self::PESAN_STATUS, 404);
        }
        $low = HrisLowongan::query()->find($l->lowongan_id);
        [$status, $keterangan] = match (true) {
            in_array($l->tahap, ['BARU', HrisLamaranService::PRASELEKSI], true) => ['DITERIMA', 'Lamaran sudah diterima HR dan menunggu ditinjau.'],
            in_array($l->tahap, [...HrisLamaranService::AKHIR, HrisLamaranService::ARSIP], true) => ['SELESAI', 'Proses seleksi untuk lamaran ini sudah selesai. Terima kasih sudah melamar.'],
            default => ['DIPROSES', 'Lamaranmu sedang diproses. HR akan menghubungi lewat WhatsApp.'],
        };

        return ['nomor_bukti' => (string) $l->nomor_bukti, 'posisi' => (string) ($low->posisi ?? ''),
            'dikirim' => $l->created_at->utc()->format('Y-m-d\TH:i:s\Z'), 'status' => $status, 'keterangan' => $keterangan];
    }

    // ---------------------------------------------------------------- invitations

    private function cariUndangan(string $token): ?HrisKarirUndangan
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token) !== 1) {
            return null;
        }

        return HrisKarirUndangan::query()->where('token_hash', hash('sha256', $token))->first();
    }

    private function tidakBerlaku(): HrisError
    {
        return new HrisError('undangan_tidak_berlaku', self::PESAN_UNDANGAN, 404);
    }

    /**
     * Wrong, used, revoked and closed all answer the same 404, so a guessed
     * token learns nothing about its state.
     *
     * @return array{0:HrisKarirUndangan,1:?HrisLowongan,2:?HrisLamaran}
     */
    private function undanganAktif(string $token): array
    {
        $u = $this->cariUndangan($token);
        if (! $u || $u->status !== 'MENUNGGU') {
            throw $this->tidakBerlaku();
        }
        if ($u->tujuan === 'LAMAR') {
            $low = HrisLowongan::query()->find($u->lowongan_id);
            if (! $low || ! self::terbuka($low)) {
                throw $this->tidakBerlaku();
            }

            return [$u, $low, null];
        }
        $lam = HrisLamaran::query()->find($u->lamaran_id);
        if (! $lam) {
            throw $this->tidakBerlaku();
        }

        return [$u, HrisLowongan::query()->find($lam->lowongan_id), $lam];
    }

    /** GET /karir/undangan/{token}: only a masked identity, never the real name or number. */
    public function infoUndangan(string $token): array
    {
        [$u, $low] = $this->undanganAktif($token);
        $k = HrisKandidat::query()->find($u->kandidat_id);
        if (! $k) {
            throw $this->tidakBerlaku();
        }

        return ['tujuan' => $u->tujuan, 'nama_samar' => self::namaSamar((string) $k->nama), 'hp_samar' => self::hpSamar((string) $k->hp),
            'lowongan' => $low ? $this->bentukLowonganPublik($low) : null, 'persetujuan' => $this->persetujuan()];
    }

    public static function namaSamar(string $nama): string
    {
        $nama = trim($nama);
        $n = mb_strlen($nama);
        if ($n <= 3) {
            return mb_substr($nama, 0, 1).'***';
        }

        return mb_substr($nama, 0, 2).'***'.mb_substr($nama, -1);
    }

    /** `08******123`: local form, first two and last three digits. */
    public static function hpSamar(string $hp): string
    {
        $n = (string) preg_replace('/\D/', '', $hp);
        if (str_starts_with($n, '62')) {
            $n = '0'.substr($n, 2);
        }
        if (strlen($n) < 8) {
            return '***';
        }

        return substr($n, 0, 2).str_repeat('*', strlen($n) - 5).substr($n, -3);
    }

    /**
     * POST /karir/undangan/{token}. The invitation is spent in the same
     * transaction that stores the answer; a validation error spends nothing.
     *
     * @return array{status:int,data:array{nomor_bukti:string,posisi:string,waktu:string}}
     */
    public function kirimUndangan(string $token, array $in, ?UploadedFile $cv, string $ipHash): array
    {
        if ($this->tampaknyaBot($in)) {
            return ['status' => 201, 'data' => ['nomor_bukti' => $this->kodeBukti(), 'posisi' => '', 'waktu' => gmdate('Y-m-d\TH:i:s\Z')]];
        }
        // A retry after a lost answer: the same form key on the Lamaran this invitation created.
        $u = $this->cariUndangan($token);
        if ($u && $u->status === 'TERPAKAI' && $u->tujuan === 'LAMAR'
            && preg_match('/^[A-Za-z0-9_-]{16,64}$/', self::s($in['kunci'] ?? '')) === 1
            && ($ada = HrisLamaran::query()->where('kunci_kirim', self::s($in['kunci']))->where('undangan_id', $u->id)->first())) {
            return ['status' => 200, 'data' => $this->bukti($ada)];
        }

        [$u, $low, $lam] = $this->undanganAktif($token);
        $lengkapi = $u->tujuan === 'LENGKAPI';
        $kunci = $this->kunci($in);
        $d = $this->validasi($in, $cv, $lengkapi ? 'LENGKAPI' : 'LAMAR_UNDANGAN', (string) ($low->jenis_kerja ?? 'KARYAWAN'));
        $this->cekVersi($in);

        $berkas = $cv ? $this->cv->simpan($cv) : null;
        $buang = null;
        try {
            $hasil = DB::connection('core')->transaction(function () use ($u, $d, $berkas, $kunci, $ipHash, $lengkapi, &$buang) {
                $u = HrisKarirUndangan::query()->lockForUpdate()->findOrFail($u->id);
                if ($u->status !== 'MENUNGGU') {
                    throw $this->tidakBerlaku();
                }
                $k = HrisKandidat::query()->lockForUpdate()->find($u->kandidat_id);
                if (! $k) {
                    throw $this->tidakBerlaku();
                }
                if ($lengkapi) {
                    $lam = HrisLamaran::query()->lockForUpdate()->find($u->lamaran_id);
                    if (! $lam) {
                        throw $this->tidakBerlaku();
                    }
                    $l = $this->lengkapiLamaran($lam, $k, $d, $berkas, $ipHash, $buang);
                    $low = HrisLowongan::query()->find($l->lowongan_id);
                } else {
                    $low = HrisLowongan::query()->lockForUpdate()->find($u->lowongan_id);
                    if (! $low || ! self::terbuka($low)) {
                        throw $this->tidakBerlaku();
                    }
                    if (HrisLamaran::query()->where('kandidat_id', $k->id)->where('lowongan_id', $low->id)->exists()) {
                        throw new HrisError('lamaran_sudah_ada', 'Anda sudah tercatat melamar di lowongan ini.', 409);
                    }
                    $sama = HrisKandidat::query()->where('hp_hash', $k->hp_hash)->where('id', '!=', $k->id)->exists();
                    $l = $this->buatLamaran($k, $low, $d, $berkas, $kunci, $sama, $u->id);
                    $k->fill(['terakhir_aktif_at' => PunchRules::ms(), 'hapus_setelah' => null])->save();
                    $this->catatPersetujuan($l, $k->id, $d, $berkas['sha256'] ?? null, $ipHash);
                }
                $u->fill(['status' => 'TERPAKAI', 'terpakai_at' => PunchRules::ms(), 'lamaran_id' => $l->id])->save();
                $this->audit->record(self::AKTOR, $lengkapi ? 'lamaran_dilengkapi' : 'lamaran_website', 'hris_lamaran', $l->id,
                    ['undangan_id' => $u->id, 'kandidat_id' => $k->id, 'ada_cv' => $berkas !== null, 'versi_persetujuan' => $d['versi']]);

                return $this->bukti($l, $low);
            });
        } catch (\Throwable $e) {
            $this->cv->hapus($berkas['path'] ?? null);
            throw $e;
        }
        $this->cv->hapus($buang);

        return ['status' => 201, 'data' => $hasil];
    }

    /**
     * LENGKAPI: attach the CV and the consent to the existing Lamaran. Its
     * `sumber`, stage and Kandidat data stay exactly as HR recorded them.
     */
    private function lengkapiLamaran(HrisLamaran $lam, HrisKandidat $k, array $d, ?array $berkas, string $ipHash, ?string &$buang): HrisLamaran
    {
        $ubah = [];
        if ($berkas !== null) {
            $buang = $lam->cv_path;
            $ubah += ['cv_path' => $berkas['path'], 'cv_nama' => $berkas['nama'], 'teks_cv' => $berkas['teks']];
        }
        if ($d['pengalaman'] !== '' || $d['pengalaman_lama'] !== '') {
            $formulir = (array) ($lam->formulir ?? []);
            $formulir['lengkapi'] = array_filter(['pengalaman_lama' => $d['pengalaman_lama'], 'pengalaman' => $d['pengalaman']], fn (string $x) => $x !== '')
                + ['waktu' => PunchRules::ms()];
            $ubah['formulir'] = $formulir;
        }
        if ($lam->nomor_bukti === null) {
            $ubah['nomor_bukti'] = $this->kodeBuktiBaru();
        }
        if ($ubah !== []) {
            $lam->fill($ubah)->save();
        }
        $this->catatPersetujuan($lam, $k->id, $d, $berkas['sha256'] ?? null, $ipHash);
        $k->fill(['terakhir_aktif_at' => PunchRules::ms()])->save();
        $this->lamaran->hitungRetensi($k->fresh());

        return $lam->fresh();
    }
}
