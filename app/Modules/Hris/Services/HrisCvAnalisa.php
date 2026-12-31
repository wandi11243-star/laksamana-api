<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLamaranAnalisa;
use App\Modules\Hris\Models\HrisLamaranAnalisaCocok;
use App\Modules\Hris\Models\HrisLowongan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Analisa CV": the AI reading HR asks for with a button, never on its own.
 * One call compares one CV with every vacancy HR chose.
 *
 * What leaves this server is the CV text without identity (RedaksiPii::untukAi),
 * the positions and their criteria. The AI answers per criterion with a
 * quote; a quote that is not in the CV does not count. The score and the group
 * come from the rules below, so the same answer always gives the same group.
 * It is advice: nothing here files an application or moves a stage.
 * The recruitment agent may send its own reading instead (bahanAgen, hasilAgen).
 *
 * Inside this class one reading is an array: sidik (of the CV text), versi,
 * hasil (summary and lists), model, oleh, waktu, and cocok, keyed by vacancy id
 * with kelompok, skor, kriteria and the sidik of that vacancy's criteria.
 */
final class HrisCvAnalisa
{
    public const VERSI_PROMPT = 'HRIS-CV-5';

    public const AKSI = 'cv_dianalisa_ai';

    /** Apart from AKSI, which counts the paid calls of the month. */
    public const AKSI_AGEN = 'cv_dianalisa_agen';

    private const VERSI_AGEN = 'AGEN-1';

    /** The CV clearly fails a must-have requirement; HR decides whether to archive. */
    public const TIDAK_SYARAT = 'TIDAK_SYARAT';

    /** Keeps one answer short enough to arrive within the time limit. */
    public const MAKS_LOWONGAN = 8;

    private const BOBOT = ['TERPENUHI' => 1.0, 'SEBAGIAN' => 0.5, 'TIDAK_TERLIHAT' => 0.0, 'BERTENTANGAN' => 0.0];

    private const MAKS_KRITERIA = 20;

    private const MAKS_TUGAS = 1500;

    /** About ten full pages; far above any CV worth reading. */
    private const MAKS_HURUF = 30000;

    private const TANPA_TEKS = 'CV ini berupa foto atau hasil pindaian, jadi teksnya belum bisa dibaca AI. Nilai sendiri dari CV-nya.';

    public function __construct(
        private readonly CvScreener $ai,
        private readonly HrisAuditService $audit,
    ) {}

    /**
     * The chosen vacancies that are being filled (HrisLowongan::scopeDicari), each with criteria to judge by.
     *
     * @param  array<int,string>  $ids
     * @return array<int,HrisLowongan>
     */
    public function lowongan(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > self::MAKS_LOWONGAN) {
            throw new HrisError('validation_failed', 'Pilih 1 sampai '.self::MAKS_LOWONGAN.' lowongan untuk dibandingkan.', 422);
        }
        $rows = HrisLowongan::query()->whereIn('id', $ids)->dicari()->orderBy('id')->get();
        if ($rows->count() !== count($ids)) {
            throw new HrisError('lowongan_tutup', 'Ada lowongan yang sudah tidak dibuka. Muat ulang lalu pilih lagi.', 409);
        }
        foreach ($rows as $low) {
            if (self::kriteria($low) === []) {
                throw new HrisError('kriteria_kosong', "Lowongan {$low->posisi} belum punya kriteria atau syarat wajib, jadi AI tidak tahu apa yang dinilai. Isi dulu.", 422);
            }
        }

        return $rows->all();
    }

    /**
     * A CV that is not saved yet. The result waits in the cache so that filing
     * this CV as a Lamaran keeps it without paying twice.
     *
     * @param  array{id:string,name:string}  $me
     * @param  array<int,HrisLowongan>  $lowongan
     */
    public function berkas(array $me, array $lowongan, string $bytes, string $namaBerkas, string $namaKandidat): array
    {
        $teks = in_array(CvBerkas::jenisDariKepala(substr($bytes, 0, 12)), [null, 'pdf'], true)
            ? EkstraksiCv::dariBerkas($namaBerkas, $bytes)['teks'] : '';
        // An empty name field still must not send the name along.
        $namaKandidat = trim($namaKandidat) !== '' ? $namaKandidat : (string) HrisCvPemindai::kontak($teks)['nama'];

        return self::bentuk($this->jalankan($me, $lowongan, $teks, $namaKandidat, null), $teks);
    }

    /**
     * @param  array{id:string,name:string}  $me
     * @param  array<int,HrisLowongan>  $lowongan
     */
    public function lamaran(array $me, HrisLamaran $l, array $lowongan): void
    {
        $nama = (string) HrisKandidat::query()->whereKey($l->kandidat_id)->value('nama');
        $this->simpan($l, $this->jalankan($me, $lowongan, (string) $l->teks_cv, $nama, $l));
    }

    /**
     * What the recruitment agent needs to read one CV with its own AI: the text
     * without identity and the criteria. Both `sidik` come back with the answer.
     *
     * @param  array<int,string>  $ids  empty: the vacancy applied to, then the other open ones
     */
    public function bahanAgen(HrisLamaran $l, array $ids): array
    {
        $teks = $this->teksAgen($l);
        if ($ids === []) {
            $ids = HrisLowongan::query()->dicari()->orderBy('id')->get()
                ->filter(fn (HrisLowongan $low) => self::kriteria($low) !== [])
                ->sortByDesc(fn (HrisLowongan $low) => $low->id === $l->lowongan_id)->take(self::MAKS_LOWONGAN)->pluck('id')->all();
        }

        return ['lamaran_id' => $l->id, 'sidik' => self::sidikCv((string) $l->teks_cv), 'teks_cv' => $teks,
            'lowongan' => array_map(function (HrisLowongan $low): array {
                $wajib = self::syarat($low);

                return ['lowongan_id' => $low->id, 'posisi' => (string) $low->posisi, 'tugas' => self::tugas($low), 'sidik' => self::sidikLowongan($low),
                    'kriteria' => array_map(fn (string $k, int $n) => ['no' => $n + 1, 'teks' => $k, 'wajib' => in_array($k, $wajib, true)],
                        self::kriteria($low), array_keys(self::kriteria($low)))];
            }, $ids === [] ? [] : $this->lowongan($ids))];
    }

    /**
     * Stores the agent's own reading under the same rules as ours: a quote that
     * is not in the CV does not count, and score and group are computed here.
     *
     * @param  array{id:string,name:string}  $me
     * @param  array<string,mixed>  $d  validated by HrisAnalisaCvController::hasil
     */
    public function hasilAgen(array $me, HrisLamaran $l, array $d): void
    {
        $teks = $this->teksAgen($l);
        $sidik = self::sidikCv((string) $l->teks_cv);
        $kiriman = array_column($d['lowongan'], null, 'lowongan_id');
        $lowongan = $this->lowongan(array_map('strval', array_keys($kiriman)));
        $berubah = $d['sidik'] !== $sidik;
        $soal = $jawab = [];
        foreach ($lowongan as $i => $low) {
            $k = $kiriman[$low->id];
            $berubah = $berubah || $k['sidik'] !== self::sidikLowongan($low);
            $soal[$i] = self::kriteria($low);
            $jawab[$i] = ['no' => $i + 1, 'kriteria' => $k['kriteria']];
        }
        if ($berubah) {
            throw new HrisError('bahan_berubah', 'CV atau kriteria lowongan berubah sejak bahan diambil. Ambil bahan lagi lalu analisa ulang.', 409);
        }
        foreach ($soal as $i => $kriteria) {
            $no = array_map('intval', array_column($jawab[$i]['kriteria'], 'no'));
            sort($no);
            if ($no !== range(1, count($kriteria))) {
                throw new HrisError('validation_failed', "Setiap kriteria lowongan {$lowongan[$i]->posisi} harus dijawab tepat satu kali.", 422);
            }
        }
        $diperiksa = self::periksa(['lowongan' => $jawab], $soal, $teks);
        foreach ($jawab as $i => $j) {
            foreach ($j['kriteria'] as $k) {
                $n = (int) $k['no'] - 1;
                $alasan = self::kalimat($k['alasan'] ?? '', 300);
                // A status that fell for lack of a real quote takes its reason with it.
                if ($alasan !== '' && $diperiksa[$i][$n]['status'] === $k['status']) {
                    $diperiksa[$i][$n]['alasan'] = $alasan;
                }
            }
        }
        $cocok = self::cocokkan($diperiksa, $lowongan);
        $oleh = mb_substr(trim((string) ($me['name'] ?? '')), 0, 120);
        $model = self::kalimat($d['model'] ?? '', 60);
        $skor = array_map(fn (array $c) => $c['skor'], $cocok);
        $lama = HrisLamaranAnalisa::query()->with('cocok')->where('lamaran_id', $l->id)->where('sidik', $sidik)->first();
        $h = ['sidik' => $sidik, 'versi' => self::VERSI_AGEN, 'hasil' => self::uraian($d), 'model' => $model === '' ? 'agen' : $model,
            'oleh' => $oleh, 'waktu' => PunchRules::ms(), 'cocok' => $cocok + ($lama === null ? [] : self::dariBaris($lama)['cocok'])];
        DB::connection('core')->transaction(function () use ($l, $h, $oleh, $skor): void {
            $this->simpan($l, $h);
            $this->audit->record($oleh, self::AKSI_AGEN, 'hris_lamaran', (string) $l->id, ['skor' => $skor, 'model' => $h['model']]);
        });
        // tempel() looks here first, so an older reading must not win.
        Cache::put(self::kunci($sidik), $h, now()->addDay());
    }

    private function teksAgen(HrisLamaran $l): string
    {
        if (trim((string) $l->teks_cv) === '') {
            throw new HrisError('cv_tanpa_teks', self::TANPA_TEKS, 422);
        }

        return RedaksiPii::untukAi(mb_substr((string) $l->teks_cv, 0, self::MAKS_HURUF),
            (string) HrisKandidat::query()->whereKey($l->kandidat_id)->value('nama'));
    }

    /** Keeps the reading already made of this same CV, just now or on an earlier Lamaran of this person. */
    public function tempel(HrisLamaran $l): void
    {
        self::aman(function () use ($l): void {
            $sidik = self::sidikCv((string) $l->teks_cv);
            $h = Cache::get(self::kunci($sidik));
            if (! is_array($h) && trim((string) $l->teks_cv) !== '') {
                $lama = HrisLamaranAnalisa::query()->with('cocok')->where('sidik', $sidik)
                    ->whereIn('lamaran_id', HrisLamaran::query()->where('kandidat_id', $l->kandidat_id)->where('id', '!=', $l->id)->select('id'))
                    ->orderByDesc('waktu')->first();
                $h = $lama === null ? null : self::dariBaris($lama);
            }
            if (is_array($h)) {
                $this->simpan($l, $h);
            }
        });
    }

    /**
     * The stored readings, best fit first. `usang` on the whole: the CV changed
     * since. `usang` on a vacancy: its position or criteria changed since.
     *
     * @param  iterable<HrisLamaran>  $lamaran
     * @return array<string,array<string,mixed>> by Lamaran id; no key when never analysed
     */
    public function untuk(iterable $lamaran): array
    {
        $teks = [];
        foreach ($lamaran as $l) {
            $teks[(string) $l->id] = (string) $l->teks_cv;
        }
        $rows = $teks === [] ? null : self::aman(fn () => HrisLamaranAnalisa::query()->with('cocok')
            ->whereIn('lamaran_id', array_keys($teks))->get());
        if ($rows === null) {
            return [];
        }
        $low = HrisLowongan::query()->whereIn('id', $rows->flatMap(fn ($a) => $a->cocok->pluck('lowongan_id'))->unique()->all())->get()->keyBy('id');
        $out = [];
        foreach ($rows as $a) {
            $out[(string) $a->lamaran_id] = self::bentuk(self::dariBaris($a), $teks[(string) $a->lamaran_id], $low->all());
        }

        return $out;
    }

    /**
     * Group and score for the vacancy each Lamaran is in.
     *
     * @param  array<int,string>  $lamaranIds
     * @return array<string,array{kelompok:string,skor:int}>
     */
    public function ringkas(array $lamaranIds): array
    {
        $out = [];
        $rows = $lamaranIds === [] ? [] : self::aman(fn () => HrisLamaranAnalisaCocok::query()
            ->join('hris_lamaran_analisa as a', 'a.id', '=', 'hris_lamaran_analisa_cocok.analisa_id')
            ->join('hris_lamaran as l', fn ($j) => $j->on('l.id', '=', 'a.lamaran_id')
                ->on('l.lowongan_id', '=', 'hris_lamaran_analisa_cocok.lowongan_id'))
            ->whereIn('l.id', $lamaranIds)->get(['l.id as lid', 'hris_lamaran_analisa_cocok.kelompok', 'hris_lamaran_analisa_cocok.skor']));
        foreach ($rows ?? [] as $a) {
            $out[(string) $a->lid] = ['kelompok' => $a->kelompok, 'skor' => $a->skor];
        }

        return $out;
    }

    /** @return array{aktif:bool,terpakai:int,batas:int} */
    public function kuota(): array
    {
        try {
            $this->ai->pastikanSiap();
            $aktif = true;
        } catch (HrisError) {
            $aktif = false;
        }

        return ['aktif' => $aktif, 'terpakai' => self::terpakai(), 'batas' => (int) config('hris.ai_batas_bulan')];
    }

    /** Between a deploy and its migration the tables are missing; recruitment must keep opening. */
    private static function aman(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if ($e->getCode() === '42S02') {
                return null;
            }
            throw $e;
        }
    }

    /**
     * @param  array<int,HrisLowongan>  $lowongan
     * @return array<string,mixed> one reading, see the class comment
     */
    private function jalankan(array $me, array $lowongan, string $teks, string $namaKandidat, ?HrisLamaran $l): array
    {
        if (trim($teks) === '') {
            throw new HrisError('cv_tanpa_teks', self::TANPA_TEKS, 422);
        }
        $sidik = self::sidikCv($teks);
        $baris = $l === null ? null : HrisLamaranAnalisa::query()->with('cocok')->where('lamaran_id', $l->id)->first();
        $lama = array_filter([$baris === null ? null : self::dariBaris($baris), Cache::get(self::kunci($sidik))],
            fn ($h) => is_array($h) && $h['sidik'] === $sidik && $h['versi'] === self::VERSI_PROMPT);
        foreach ($lama as $h) {
            if (self::mencakup($h, $lowongan)) {
                return $h;
            }
        }
        $this->ai->pastikanSiap();
        $this->cekBatas();
        // One paid call per CV, also when the button is pressed on two screens at once.
        $kunci = Cache::lock('hris-cv-analisa-jalan:'.$sidik, 150);
        if (! $kunci->get()) {
            throw new HrisError('sedang_dianalisa', 'CV ini sedang dianalisa. Tunggu sebentar lalu buka lagi.', 409);
        }
        try {
            @set_time_limit(150);
            $aman = RedaksiPii::untukAi(mb_substr($teks, 0, self::MAKS_HURUF), $namaKandidat);
            $soal = array_map(fn (HrisLowongan $low) => ['posisi' => (string) $low->posisi, 'tugas' => self::tugas($low), 'kriteria' => self::kriteria($low)], $lowongan);
            $r = $this->ai->nilai($aman, $soal);
            $cocok = self::cocokkan(self::periksa($r['jawaban'], array_column($soal, 'kriteria'), $aman), $lowongan);
            // The consent HR confirmed, who pressed and what it used; never the CV text.
            $oleh = mb_substr(trim((string) ($me['name'] ?? '')), 0, 120);
            $this->audit->record($oleh, self::AKSI, $l === null ? '' : 'hris_lamaran', $l === null ? '' : (string) $l->id,
                ['kandidat_setuju' => true, 'skor' => array_map(fn (array $c) => $c['skor'], $cocok), 'model' => $r['model'],
                    'versi_prompt' => self::VERSI_PROMPT, 'token_masuk' => $r['token_masuk'], 'token_keluar' => $r['token_keluar']]);
            // Vacancies compared earlier with this same CV stay.
            foreach ($lama as $h) {
                $cocok += $h['cocok'];
            }
            $h = ['sidik' => $sidik, 'versi' => self::VERSI_PROMPT, 'hasil' => self::uraian($r['jawaban']), 'model' => $r['model'],
                'oleh' => $oleh, 'waktu' => PunchRules::ms(), 'cocok' => $cocok];
            Cache::put(self::kunci($sidik), $h, now()->addDay());

            return $h;
        } finally {
            $kunci->release();
        }
    }

    /**
     * @param  array<int,array<int,array{teks:string,status:string,kutipan:?string,alasan?:string}>>  $diperiksa  from periksa()
     * @param  array<int,HrisLowongan>  $lowongan
     * @return array<string,array{kelompok:string,skor:int,kriteria:array<int,array<string,mixed>>,sidik:string}> by vacancy id
     */
    private static function cocokkan(array $diperiksa, array $lowongan): array
    {
        $cocok = [];
        foreach ($diperiksa as $i => $kriteria) {
            $wajib = self::syarat($lowongan[$i]);
            $kriteria = array_map(fn (array $k) => $k + ['wajib' => in_array($k['teks'], $wajib, true)], $kriteria);
            [$kelompok, $skor] = self::nilai($kriteria);
            $cocok[(string) $lowongan[$i]->id] = ['kelompok' => $kelompok, 'skor' => $skor, 'kriteria' => $kriteria, 'sidik' => self::sidikLowongan($lowongan[$i])];
        }

        return $cocok;
    }

    private static function terpakai(): int
    {
        return HrisAudit::query()->where('aksi', self::AKSI)
            ->where('waktu', '>=', now('Asia/Jakarta')->startOfMonth()->getTimestampMs())->count();
    }

    private function cekBatas(): void
    {
        $batas = (int) config('hris.ai_batas_bulan');
        if (self::terpakai() >= $batas) {
            throw new HrisError('ai_batas_bulan', "Batas {$batas} analisa AI bulan ini sudah habis. Nilai sendiri dulu, atau minta admin menaikkan batasnya.", 429);
        }
    }

    private function simpan(HrisLamaran $l, array $h): void
    {
        DB::connection('core')->transaction(function () use ($l, $h): void {
            $a = HrisLamaranAnalisa::query()->updateOrCreate(['lamaran_id' => $l->id], ['hasil' => $h['hasil'], 'sidik' => $h['sidik'],
                'model' => $h['model'], 'versi_prompt' => $h['versi'], 'oleh' => $h['oleh'], 'waktu' => $h['waktu']]);
            $a->cocok()->delete();
            foreach ($h['cocok'] as $lowonganId => $c) {
                $a->cocok()->create(['lowongan_id' => $lowonganId] + $c);
            }
        });
    }

    private static function dariBaris(HrisLamaranAnalisa $a): array
    {
        return ['sidik' => $a->sidik, 'versi' => $a->versi_prompt, 'hasil' => $a->hasil, 'model' => $a->model, 'oleh' => $a->oleh, 'waktu' => $a->waktu,
            'cocok' => $a->cocok->mapWithKeys(fn (HrisLamaranAnalisaCocok $c) => [(string) $c->lowongan_id => [
                'kelompok' => $c->kelompok, 'skor' => $c->skor, 'kriteria' => $c->kriteria, 'sidik' => $c->sidik]])->all()];
    }

    /** @param  array<int,HrisLowongan>  $lowongan */
    private static function mencakup(array $h, array $lowongan): bool
    {
        foreach ($lowongan as $low) {
            if (($h['cocok'][(string) $low->id]['sidik'] ?? '') !== self::sidikLowongan($low)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a CV is judged by: the must-haves first, then the other criteria.
     *
     * @return array<int,string>
     */
    public static function kriteria(HrisLowongan $low): array
    {
        $sumber = trim((string) $low->kriteria) !== '' ? (string) $low->kriteria : (string) $low->kualifikasi_publik;

        return array_slice(array_values(array_unique([...self::syarat($low), ...HrisKriteriaTerlarang::buang(self::butir($sumber))])), 0, self::MAKS_KRITERIA);
    }

    /** @return array<int,string> the must-haves */
    private static function syarat(HrisLowongan $low): array
    {
        return HrisKriteriaTerlarang::buang(self::butir((string) $low->syarat_wajib));
    }

    /** @return array<int,array{teks:string,jenis:string}> criteria left out because they name a personal trait */
    public static function dilewati(HrisLowongan $low): array
    {
        return HrisKriteriaTerlarang::temuan(array_values(array_unique([...self::butir((string) $low->syarat_wajib), ...self::butir((string) $low->kriteria)])));
    }

    /** The public list of duties, so the AI can tell related experience from unrelated. */
    private static function tugas(HrisLowongan $low): string
    {
        return mb_substr(trim((string) $low->tanggung_jawab), 0, self::MAKS_TUGAS);
    }

    /**
     * One criterion per line or semicolon. Commas stay: "Excel, Word" is one line HR wrote.
     *
     * @return array<int,string>
     */
    private static function butir(string $sumber): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;•]+/u', $sumber) ?: [] as $b) {
            $b = trim((string) preg_replace(['/\s+/u', '/^\s*(?:[-*·]|\d{1,2}[.)])\s*/u'], [' ', ''], $b));
            if (mb_strlen($b) >= 3 && ! in_array($b, $out, true)) {
                $out[] = mb_substr($b, 0, 200);
            }
        }

        return array_slice($out, 0, self::MAKS_KRITERIA);
    }

    /**
     * Keeps only what the contract allows. A status without a quote that really
     * is in the CV falls back to TIDAK_TERLIHAT.
     *
     * @param  array<int,array<int,string>>  $soal  criteria per vacancy, in the order they were sent
     * @return array<int,array<int,array{teks:string,status:string,kutipan:?string}>>
     */
    public static function periksa(array $jawaban, array $soal, string $teks): array
    {
        $per = [];
        foreach (is_array($jawaban['lowongan'] ?? null) ? $jawaban['lowongan'] : [] as $j) {
            $i = is_array($j) ? (int) ($j['no'] ?? 0) - 1 : -1;
            foreach (isset($soal[$i]) && is_array($j['kriteria'] ?? null) ? $j['kriteria'] : [] as $k) {
                if (is_array($k) && isset(self::BOBOT[$k['status'] ?? '']) && isset($soal[$i][(int) ($k['no'] ?? 0) - 1])) {
                    $per[$i][(int) $k['no'] - 1] = $k;
                }
            }
        }
        $badan = self::polos($teks);
        $hasil = [];
        foreach ($soal as $i => $kriteria) {
            // A vacancy the AI skipped would otherwise look like a bad fit.
            if (! isset($per[$i])) {
                throw new HrisError('ai_gagal', 'Jawaban AI tidak lengkap. Coba lagi.', 503);
            }
            foreach ($kriteria as $n => $teksKriteria) {
                $kutipan = self::kalimat($per[$i][$n]['kutipan'] ?? '', 300);
                $polos = self::polos($kutipan);
                $terbukti = mb_strlen($polos) >= 3 && str_contains(" {$badan} ", " {$polos} ");
                $status = $terbukti ? (string) $per[$i][$n]['status'] : 'TIDAK_TERLIHAT';
                $hasil[$i][] = ['teks' => $teksKriteria, 'status' => $status, 'kutipan' => $status === 'TIDAK_TERLIHAT' ? null : $kutipan];
            }
        }

        return $hasil;
    }

    /** @return array{ringkasan:string,kekuatan:array<int,string>,perlu_digali:array<int,string>,pertanyaan:array<int,string>} */
    public static function uraian(array $jawaban): array
    {
        return ['ringkasan' => self::kalimat($jawaban['ringkasan'] ?? '', 800),
            'kekuatan' => self::daftar($jawaban['kekuatan'] ?? []), 'perlu_digali' => self::daftar($jawaban['perlu_digali'] ?? []),
            'pertanyaan' => self::daftar($jawaban['pertanyaan'] ?? [])];
    }

    /**
     * A CV that is silent about a criterion is never "Kurang Cocok": crew write
     * short CVs. A silent must-have only keeps it from being Potensial.
     *
     * @param  array<int,array{status:string,wajib?:bool}>  $kriteria
     * @return array{0:string,1:int}
     */
    public static function nilai(array $kriteria): array
    {
        $status = array_column($kriteria, 'status');
        $skor = (int) round(array_sum(array_map(fn (string $s) => self::BOBOT[$s], $status)) / max(1, count($status)) * 100);
        $bertentangan = in_array('BERTENTANGAN', $status, true);
        $belumJelas = array_filter($kriteria, fn (array $k) => ($k['wajib'] ?? false) && $k['status'] === 'TIDAK_TERLIHAT') !== [];

        return [match (true) {
            array_filter($kriteria, self::gagalWajib(...)) !== [] => self::TIDAK_SYARAT,
            $skor >= 70 && ! $bertentangan && ! $belumJelas => 'POTENSIAL',
            $skor < 40 && $bertentangan => 'KURANG_COCOK',
            default => 'PERLU_DICEK',
        }, $skor];
    }

    /** @param  array{status:string,wajib?:bool}  $k */
    public static function gagalWajib(array $k): bool
    {
        return ($k['wajib'] ?? false) && $k['status'] === 'BERTENTANGAN';
    }

    /** @param  array<string,HrisLowongan>|null  $low  vacancies by id; read here when not given */
    private static function bentuk(array $h, string $teks, ?array $low = null): array
    {
        $low ??= HrisLowongan::query()->whereIn('id', array_map('strval', array_keys($h['cocok'])))->get()->keyBy('id')->all();
        $cocok = [];
        foreach ($h['cocok'] as $id => $c) {
            $w = $low[$id] ?? null;
            if ($w !== null) {
                $cocok[] = ['lowongan_id' => (string) $id, 'posisi' => (string) $w->posisi, 'buka' => $w->sedangDicari(),
                    'kelompok' => $c['kelompok'], 'skor' => $c['skor'], 'kriteria' => $c['kriteria'], 'usang' => $c['sidik'] !== self::sidikLowongan($w)];
            }
        }
        $urut = fn (array $c) => [$c['buka'], $c['kelompok'] !== self::TIDAK_SYARAT, $c['skor']];
        usort($cocok, fn (array $a, array $b) => [$urut($b), $a['posisi']] <=> [$urut($a), $b['posisi']]);

        return ['cocok' => $cocok] + $h['hasil'] + ['model' => $h['model'], 'oleh' => $h['oleh'], 'waktu' => $h['waktu'],
            'usang' => $h['sidik'] !== self::sidikCv($teks)];
    }

    private static function sidikCv(string $teks): string
    {
        return hash('sha256', trim($teks));
    }

    private static function sidikLowongan(HrisLowongan $low): string
    {
        return hash('sha256', (string) json_encode([$low->posisi, self::tugas($low), self::syarat($low), self::kriteria($low)]));
    }

    private static function kunci(string $sidik): string
    {
        return 'hris-cv-analisa:'.$sidik;
    }

    private static function polos(string $s): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)));
    }

    private static function kalimat(mixed $v, int $maks): string
    {
        return is_string($v) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($v, 'UTF-8'))), 0, $maks) : '';
    }

    /** @return array<int,string> */
    private static function daftar(mixed $v): array
    {
        return array_slice(array_values(array_filter(array_map(fn ($x) => self::kalimat($x, 300), is_array($v) ? $v : []))), 0, 5);
    }
}
