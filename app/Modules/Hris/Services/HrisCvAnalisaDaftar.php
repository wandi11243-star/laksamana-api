<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLamaranAnalisaCocok;
use App\Modules\Hris\Models\HrisLowongan;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lists of the "Analisa CV" page: one row per person, their newest Lamaran
 * that has a CV. Reads only; the AI runs in HrisCvAnalisa.
 */
final class HrisCvAnalisaDaftar
{
    /**
     * BELUM: still being screened and never analysed. SUDAH: has a result, best fit first.
     * GUGUR: still being screened, but the CV fails a must-have of the vacancy applied to.
     */
    public const SUMBER = ['CALON', 'BELUM', 'BUFFER', 'SUDAH', 'GUGUR'];

    /** NILAI: best quick screening first (HrisSaringCepat). SKOR_BOT: best AI reading first. */
    public const URUT = ['TERBARU', 'NILAI', 'SKOR_BOT'];

    /** Stages where a CV is what HR decides on. */
    public const TAHAP_SARING = [HrisLamaranService::PRASELEKSI, 'BARU', 'DISARING'];

    private const PER_HALAMAN = 30;

    public function __construct(
        private readonly HrisCvAnalisa $analisa,
        private readonly HrisRekrutmenBufferService $buffer,
        private readonly HrisTandaPelamar $tanda,
    ) {}

    /** @return array{0:array<int,array<string,mixed>>,1:array<string,mixed>} rows and meta */
    public function daftar(string $sumber, string $lowonganId, int $halaman, string $urut = 'TERBARU', string $kelompok = ''): array
    {
        $now = PunchRules::ms();
        $dicari = HrisLowongan::query()->dicari()->orderBy('posisi')->get();
        $sasaran = $lowonganId === '' ? null : HrisLowongan::query()->find($lowonganId);
        $isiKumpulan = $sasaran?->kumpulan() === true;
        // A CV folder only narrows the list: its people are judged for the real vacancies.
        $sasaran = $isiKumpulan ? null : $sasaran;
        $lowonganNilai = $isiKumpulan ? '' : $lowonganId;
        // Failing a requirement is about one Lamaran, so there an older one counts too.
        $q = match ($sumber) {
            // A CV without a vacancy may fit any of them, so it stays in the list of each.
            'CALON' => $this->dasar()->where('hris_lamaran.tahap', HrisLamaranService::PRASELEKSI)
                ->when($lowonganId !== '', fn (Builder $x) => $x->where(fn (Builder $w) => $w->where('hris_lamaran.lowongan_id', $lowonganId)->when(! $isiKumpulan, fn (Builder $y) => $y->orWhereNull('hris_lamaran.lowongan_id')->orWhereIn('hris_lamaran.lowongan_id', self::idKumpulan())))),
            'GUGUR' => $this->gugur(),
            default => $this->dasar()->whereNotNull('hris_lamaran.cv_path')
                ->whereNotExists(fn ($w) => $w->selectRaw('1')->from('hris_lamaran as baru')
                    ->whereColumn('baru.kandidat_id', 'hris_lamaran.kandidat_id')->whereNotNull('baru.cv_path')
                    ->where('baru.tahap', '<>', HrisLamaranService::ARSIP)->whereColumn('baru.id', '>', 'hris_lamaran.id')),
        };
        match ($sumber) {
            'BUFFER' => $q->whereIn('hris_lamaran.kandidat_id', $this->idBuffer()),
            'SUDAH' => $this->sudah($q, $lowonganNilai),
            'CALON', 'GUGUR' => null,
            default => $q->whereIn('hris_lamaran.tahap', self::TAHAP_SARING)->whereNotExists(fn ($w) => $w->selectRaw('1')
                ->from('hris_lamaran_analisa as a')->whereColumn('a.lamaran_id', 'hris_lamaran.id')),
        };
        $halaman = max(1, $halaman);
        $mulai = ($halaman - 1) * self::PER_HALAMAN;
        // Neither the score nor the tab is a column: both depend on today's date, so all waiting applicants are read.
        $jumlah = null;
        if ($sumber === 'CALON' || $urut === 'NILAI') {
            $kunci = $this->nilaiSemua($q, $dicari->all(), $sasaran, $now);
        }
        if ($sumber === 'CALON') {
            $jumlah = array_merge(array_fill_keys(HrisKelompokCalon::SEMUA, 0), array_count_values(array_column($kunci, 'kelompok')));
            if ($kelompok !== '') {
                $kunci = array_filter($kunci, fn (array $k) => $k['kelompok'] === $kelompok);
                $q->whereIn('hris_lamaran.id', array_map('strval', array_keys($kunci)));
            }
        }
        $total = isset($kunci) ? count($kunci) : (clone $q)->count();
        if ($urut === 'NILAI') {
            $ids = array_slice(self::urutNilai($kunci), $mulai, self::PER_HALAMAN);
            $rows = $this->dasar()->whereIn('hris_lamaran.id', $ids)->get()->sortBy(fn (HrisLamaran $r) => array_search((string) $r->id, $ids, true))->values();
        } else {
            if ($urut === 'SKOR_BOT' && $sumber !== 'SUDAH') {
                $q->orderByDesc(fn ($w) => $this->skorBot($w, $lowonganNilai)->selectRaw('max(case when c.kelompok = ? then 0 else c.skor end)', [HrisCvAnalisa::TIDAK_SYARAT]));
            }
            $rows = $q->orderByDesc('hris_lamaran.id')->offset($mulai)->limit(self::PER_HALAMAN)->get();
        }

        return [$this->bentuk($rows->all(), $dicari->all(), $sasaran, $now), ['halaman' => $halaman, 'per_halaman' => self::PER_HALAMAN, 'total' => $total, 'gugur' => $this->gugur()->count(), 'kelompok' => $jumlah,
            'lowongan' => self::lowongan($dicari->all()), 'maks_lowongan' => HrisCvAnalisa::MAKS_LOWONGAN, 'ai' => $this->analisa->kuota()]];
    }

    public function satu(HrisLamaran $l): array
    {
        return $this->bentuk([$this->dasar()->where('hris_lamaran.id', $l->id)->firstOrFail()], HrisLowongan::query()->dicari()->get()->all(), null, PunchRules::ms())[0];
    }

    /**
     * The quick score for the vacancy given, or the best of several.
     *
     * @param  array<int,HrisLowongan>  $lowongan
     * @return array<string,mixed>|null null without a vacancy to compare with
     */
    public static function saringUntuk(HrisLamaran $l, ?string $domisili, array $lowongan, int $now): ?array
    {
        $data = HrisSaringCepat::data($l->formulir, $l->teks_cv, $domisili, (string) $l->sumber, $l->created_at?->getTimestampMs());
        $atas = null;
        $terbaik = [];
        foreach ($lowongan as $low) {
            $n = HrisSaringCepat::nilai($data, HrisSaringCepat::atur($low), $now);
            // A vacancy whose requirement they fail comes after one where they fail none.
            $urut = [! in_array('TIDAK', array_column($n['syarat'], 'status'), true), $n['skor']];
            if ($atas === null || $urut > $terbaik) {
                $terbaik = $urut;
                $atas = ['lowongan_id' => (string) $low->id, 'posisi' => (string) $low->posisi] + $n;
            }
        }

        return $atas;
    }

    /**
     * What to compare with once the vacancy applied for is known: that one, or
     * every one being filled when there is none or it is only a CV folder.
     *
     * @param  array<int,HrisLowongan>|null  $dicari  read here when left out
     * @return array<int,HrisLowongan>
     */
    public static function banding(?HrisLowongan $punya, ?array $dicari = null): array
    {
        return $punya !== null && ! $punya->kumpulan() ? [$punya]
            : array_values(array_filter($dicari ?? HrisLowongan::query()->dicari()->orderBy('posisi')->get()->all(), fn (HrisLowongan $w) => ! $w->kumpulan()));
    }

    /** @return array<int,string> ids of the CV folders, open or not */
    private static function idKumpulan(): array
    {
        return HrisLowongan::query()->where('posisi', 'like', '%cv%')->get(['id', 'posisi'])
            ->filter(fn (HrisLowongan $w) => $w->kumpulan())->pluck('id')->all();
    }

    /**
     * The vacancy HR filters by, else the one applied for, else every one being filled.
     *
     * @param  array<int,HrisLowongan>  $dicari
     * @param  array<string,HrisLowongan>  $punya  by id
     * @return array<int,HrisLowongan>
     */
    private static function pembanding(HrisLamaran $l, array $dicari, array $punya, ?HrisLowongan $sasaran): array
    {
        return $sasaran !== null ? [$sasaran] : self::banding($punya[(string) $l->lowongan_id] ?? null, $dicari);
    }

    /**
     * The quick score and the tab of every Lamaran in the query.
     *
     * @param  array<int,HrisLowongan>  $dicari
     * @return array<string,array{cukup:int,skor:int,kelompok:string}> by Lamaran id
     */
    private function nilaiSemua(Builder $q, array $dicari, ?HrisLowongan $sasaran, int $now): array
    {
        $punya = $sasaran !== null ? [] : HrisLowongan::query()->whereIn('id', (clone $q)->toBase()->distinct()->pluck('hris_lamaran.lowongan_id')->filter()->all())->get()->keyBy('id')->all();
        $kunci = [];
        $bot = $this->bacaanBot($q, $sasaran);
        $baca = (clone $q)->select('hris_lamaran.id', 'hris_lamaran.lowongan_id', 'hris_lamaran.teks_cv', 'hris_lamaran.formulir', 'hris_lamaran.sumber',
            'hris_lamaran.created_at', 'hris_kandidat.domisili as kandidat_domisili');
        foreach ($baca->lazyByIdDesc(200, 'hris_lamaran.id', 'id') as $l) {
            $s = self::saringUntuk($l, $l->kandidat_domisili, self::pembanding($l, $dicari, $punya, $sasaran), $now);
            $kunci[(string) $l->id] = ['cukup' => (int) ($s['cukup'] ?? 0), 'skor' => (int) ($s['skor'] ?? 0),
                'kelompok' => self::kelompok($l, $s, $bot[(string) $l->id] ?? [], $dicari, $now)[0]];
        }

        return $kunci;
    }

    /**
     * Best first; those with nothing to judge come last.
     *
     * @param  array<string,array{cukup:int,skor:int,kelompok:string}>  $kunci
     * @return array<int,string>
     */
    private static function urutNilai(array $kunci): array
    {
        $ids = array_map('strval', array_keys($kunci));
        usort($ids, fn (string $a, string $b) => [$kunci[$b]['cukup'], $kunci[$b]['skor'], $b] <=> [$kunci[$a]['cukup'], $kunci[$a]['skor'], $a]);

        return $ids;
    }

    /**
     * The agent's readings for the vacancies being filled, or for the one HR filters by.
     *
     * @return array<string,array<int,array{posisi:string,kelompok:string,skor:int}>> by Lamaran id
     */
    private function bacaanBot(Builder $q, ?HrisLowongan $sasaran): array
    {
        $rows = HrisLamaranAnalisaCocok::query()->join('hris_lamaran_analisa as a', 'a.id', '=', 'hris_lamaran_analisa_cocok.analisa_id')
            ->whereIn('a.lamaran_id', (clone $q)->reorder()->toBase()->select('hris_lamaran.id'))
            ->whereIn('hris_lamaran_analisa_cocok.lowongan_id', $sasaran !== null ? [$sasaran->id] : HrisLowongan::query()->dicari()->select('id'))
            ->join('hris_lowongan as w', 'w.id', '=', 'hris_lamaran_analisa_cocok.lowongan_id')
            ->toBase()->get(['a.lamaran_id as lid', 'w.posisi', 'hris_lamaran_analisa_cocok.kelompok', 'hris_lamaran_analisa_cocok.skor']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->lid][] = ['posisi' => (string) $r->posisi, 'kelompok' => (string) $r->kelompok, 'skor' => (int) $r->skor];
        }

        return $out;
    }

    /**
     * @param  ?array<string,mixed>  $saring
     * @param  array<int,array{posisi:string,kelompok:string,skor:int}>  $bot
     * @param  array<int,HrisLowongan>  $dicari
     * @return array{0:string,1:string}
     */
    private static function kelompok(HrisLamaran $l, ?array $saring, array $bot, array $dicari, int $now): array
    {
        $terbuka = array_column(array_filter($dicari, fn (HrisLowongan $w) => ! $w->kumpulan()), 'id');
        $punya = $l->lowongan_id !== null && in_array((string) $l->lowongan_id, $terbuka, true);
        // Nobody can fit a vacancy that has closed since.
        if ($saring !== null && ! in_array($saring['lowongan_id'], $terbuka, true)) {
            unset($saring['posisi']);
        }
        // Nothing is being filled, but past work in a cafe still counts.
        $saring ??= HrisSaringCepat::nilai(HrisSaringCepat::data($l->formulir, $l->teks_cv, $l->kandidat_domisili, (string) $l->sumber, null), HrisSaringCepat::atur(new HrisLowongan), $now);

        return HrisKelompokCalon::tentukan($punya, $saring, $bot);
    }

    private function dasar(): Builder
    {
        return HrisLamaran::query()
            ->join('hris_kandidat', 'hris_kandidat.id', '=', 'hris_lamaran.kandidat_id')
            ->leftJoin('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id')
            ->select('hris_lamaran.*', 'hris_kandidat.nama as kandidat_nama', 'hris_kandidat.domisili as kandidat_domisili', 'hris_lowongan.posisi as low_posisi');
    }

    private function gugur(): Builder
    {
        return $this->dasar()->whereIn('hris_lamaran.tahap', self::TAHAP_SARING)
            ->whereExists(fn ($w) => $w->selectRaw('1')->from('hris_lamaran_analisa_cocok as c')
                ->join('hris_lamaran_analisa as a', 'a.id', '=', 'c.analisa_id')
                ->whereColumn('a.lamaran_id', 'hris_lamaran.id')->whereColumn('c.lowongan_id', 'hris_lamaran.lowongan_id')
                ->where('c.kelompok', HrisCvAnalisa::TIDAK_SYARAT));
    }

    /** The readings of one Lamaran for the vacancies being filled, or for the one HR filters by. */
    private function skorBot(mixed $w, string $lowonganId): mixed
    {
        return $w->from('hris_lamaran_analisa_cocok as c')
            ->join('hris_lamaran_analisa as a', 'a.id', '=', 'c.analisa_id')
            ->join('hris_lowongan as w', 'w.id', '=', 'c.lowongan_id')
            ->whereColumn('a.lamaran_id', 'hris_lamaran.id')
            ->where(fn ($x) => $x->where('w.status', 'BUKA')->orWhere(fn ($d) => $d->where('w.status', 'DRAF')->whereNotNull('w.permintaan_id')))
            ->when($lowonganId !== '', fn ($x) => $x->where('c.lowongan_id', $lowonganId));
    }

    /** Best score among open vacancies, or for the one vacancy HR filters by. */
    private function sudah(Builder $q, string $lowonganId): void
    {
        $skor = fn ($w) => $this->skorBot($w, $lowonganId);
        $q->whereNotIn('hris_lamaran.tahap', ['DITERIMA', HrisLamaranService::ARSIP])
            ->where(fn (Builder $x) => $x->whereNull('hris_lamaran.alasan_tolak')->orWhere('hris_lamaran.alasan_tolak', '!=', HrisLamaranService::ALASAN_SYARAT))
            ->whereExists(fn ($w) => $w->selectRaw('1')->from('hris_lamaran_analisa as a')->whereColumn('a.lamaran_id', 'hris_lamaran.id'))
            ->when($lowonganId !== '', fn (Builder $x) => $x->whereExists(fn ($w) => $skor($w)->selectRaw('1')))
            ->orderByDesc(fn ($w) => $skor($w)->selectRaw('max(case when c.kelompok = ? then 0 else c.skor end)', [HrisCvAnalisa::TIDAK_SYARAT]));
    }

    /** @return array<int,string> */
    private function idBuffer(): array
    {
        return collect($this->buffer->buffer(0)['kelompok'])->flatMap(fn (array $g) => array_column($g['kandidat'], 'id'))->all();
    }

    /**
     * @param  array<int,HrisLowongan>  $dicari
     * @return array<int,array{id:string,posisi:string,divisi:?string,kriteria:int,kumpulan:bool}> kriteria 0 cannot be compared; kumpulan is a CV folder
     */
    private static function lowongan(array $dicari): array
    {
        return array_map(fn (HrisLowongan $l) => ['id' => $l->id, 'posisi' => $l->posisi, 'divisi' => $l->divisi, 'kriteria' => count(HrisCvAnalisa::kriteria($l)), 'kumpulan' => $l->kumpulan()], $dicari);
    }

    /**
     * @param  array<int,HrisLamaran>  $rows
     * @param  array<int,HrisLowongan>  $dicari
     */
    private function bentuk(array $rows, array $dicari, ?HrisLowongan $sasaran, int $now): array
    {
        $punya = HrisLowongan::query()->whereIn('id', array_filter(array_map(fn ($r) => $r->lowongan_id, $rows)))->get()->keyBy('id')->all();
        $tanda = $this->tanda->untuk($rows, $now);
        $terdaftar = [];
        foreach (HrisLamaran::query()->whereIn('kandidat_id', array_map(fn ($r) => $r->kandidat_id, $rows))->get(['id', 'kandidat_id', 'lowongan_id', 'tahap']) as $x) {
            $terdaftar[$x->kandidat_id][] = ['lowongan_id' => $x->lowongan_id, 'lamaran_id' => $x->id, 'tahap' => $x->tahap];
        }
        $analisa = $this->analisa->untuk($rows);
        $bot = $this->bacaanBot($this->dasar()->whereIn('hris_lamaran.id', array_map(fn ($r) => $r->id, $rows)), $sasaran);

        return array_map(function (HrisLamaran $r) use ($terdaftar, $analisa, $dicari, $punya, $sasaran, $now, $tanda, $bot): array {
            $saring = self::saringUntuk($r, $r->kandidat_domisili, self::pembanding($r, $dicari, $punya, $sasaran), $now);
            [$kelompok, $alasan] = self::kelompok($r, $saring, $bot[(string) $r->id] ?? [], $dicari, $now);

            return ['lamaran_id' => $r->id, 'kandidat_id' => $r->kandidat_id, 'nama' => $r->kandidat_nama,
                'posisi' => $r->low_posisi, 'kumpulan' => ($punya[(string) $r->lowongan_id] ?? null)?->kumpulan() ?? false, 'tahap' => $r->tahap, 'sumber' => $r->sumber, 'dibuat' => $r->created_at?->getTimestampMs(),
                'cv_terbaca' => trim((string) $r->teks_cv) !== '', 'ada_cv' => $r->cv_path !== null, 'berubah' => (int) $r->version,
                'terdaftar' => $terdaftar[$r->kandidat_id] ?? [], 'analisa' => $analisa[$r->id] ?? null,
                'saring' => $saring, 'kelompok' => $kelompok, 'alasan_kelompok' => $alasan, 'tanda' => $tanda[$r->id] ?? []];
        }, $rows);
    }
}
