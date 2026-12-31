<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLamaran;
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

    /** Stages where a CV is what HR decides on. */
    public const TAHAP_SARING = [HrisLamaranService::PRASELEKSI, 'BARU', 'DISARING'];

    private const PER_HALAMAN = 30;

    public function __construct(
        private readonly HrisCvAnalisa $analisa,
        private readonly HrisRekrutmenBufferService $buffer,
    ) {}

    /** @return array{0:array<int,array<string,mixed>>,1:array<string,mixed>} rows and meta */
    public function daftar(string $sumber, string $lowonganId, int $halaman): array
    {
        // Failing a requirement is about one Lamaran, so there an older one counts too.
        $q = match ($sumber) {
            'CALON' => $this->dasar()->where('hris_lamaran.tahap', HrisLamaranService::PRASELEKSI),
            'GUGUR' => $this->gugur(),
            default => $this->dasar()->whereNotNull('hris_lamaran.cv_path')
                ->whereNotExists(fn ($w) => $w->selectRaw('1')->from('hris_lamaran as baru')
                    ->whereColumn('baru.kandidat_id', 'hris_lamaran.kandidat_id')->whereNotNull('baru.cv_path')
                    ->where('baru.tahap', '<>', HrisLamaranService::ARSIP)->whereColumn('baru.id', '>', 'hris_lamaran.id')),
        };
        match ($sumber) {
            'BUFFER' => $q->whereIn('hris_lamaran.kandidat_id', $this->idBuffer()),
            'SUDAH' => $this->sudah($q, $lowonganId),
            'CALON', 'GUGUR' => null,
            default => $q->whereIn('hris_lamaran.tahap', self::TAHAP_SARING)->whereNotExists(fn ($w) => $w->selectRaw('1')
                ->from('hris_lamaran_analisa as a')->whereColumn('a.lamaran_id', 'hris_lamaran.id')),
        };
        $total = (clone $q)->count();
        $halaman = max(1, $halaman);
        $rows = $q->orderByDesc('hris_lamaran.id')->offset(($halaman - 1) * self::PER_HALAMAN)->limit(self::PER_HALAMAN)->get();

        return [$this->bentuk($rows->all()), ['halaman' => $halaman, 'per_halaman' => self::PER_HALAMAN, 'total' => $total, 'gugur' => $this->gugur()->count(),
            'lowongan' => $this->lowongan(), 'maks_lowongan' => HrisCvAnalisa::MAKS_LOWONGAN, 'ai' => $this->analisa->kuota()]];
    }

    public function satu(HrisLamaran $l): array
    {
        return $this->bentuk([$this->dasar()->where('hris_lamaran.id', $l->id)->firstOrFail()])[0];
    }

    private function dasar(): Builder
    {
        return HrisLamaran::query()
            ->join('hris_kandidat', 'hris_kandidat.id', '=', 'hris_lamaran.kandidat_id')
            ->leftJoin('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id')
            ->select('hris_lamaran.*', 'hris_kandidat.nama as kandidat_nama', 'hris_lowongan.posisi as low_posisi');
    }

    private function gugur(): Builder
    {
        return $this->dasar()->whereIn('hris_lamaran.tahap', self::TAHAP_SARING)
            ->whereExists(fn ($w) => $w->selectRaw('1')->from('hris_lamaran_analisa_cocok as c')
                ->join('hris_lamaran_analisa as a', 'a.id', '=', 'c.analisa_id')
                ->whereColumn('a.lamaran_id', 'hris_lamaran.id')->whereColumn('c.lowongan_id', 'hris_lamaran.lowongan_id')
                ->where('c.kelompok', HrisCvAnalisa::TIDAK_SYARAT));
    }

    /** Best score among open vacancies, or for the one vacancy HR filters by. */
    private function sudah(Builder $q, string $lowonganId): void
    {
        $skor = fn ($w) => $w->from('hris_lamaran_analisa_cocok as c')
            ->join('hris_lamaran_analisa as a', 'a.id', '=', 'c.analisa_id')
            ->join('hris_lowongan as w', 'w.id', '=', 'c.lowongan_id')
            ->whereColumn('a.lamaran_id', 'hris_lamaran.id')
            ->where(fn ($x) => $x->where('w.status', 'BUKA')->orWhere(fn ($d) => $d->where('w.status', 'DRAF')->whereNotNull('w.permintaan_id')))
            ->when($lowonganId !== '', fn ($x) => $x->where('c.lowongan_id', $lowonganId));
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

    /** @return array<int,array{id:string,posisi:string,divisi:?string,kriteria:int}> vacancies being filled; kriteria 0 cannot be compared */
    private function lowongan(): array
    {
        return HrisLowongan::query()->dicari()->orderBy('posisi')->get()
            ->map(fn (HrisLowongan $l) => ['id' => $l->id, 'posisi' => $l->posisi, 'divisi' => $l->divisi, 'kriteria' => count(HrisCvAnalisa::kriteria($l))])->all();
    }

    /** @param  array<int,HrisLamaran>  $rows */
    private function bentuk(array $rows): array
    {
        $terdaftar = [];
        foreach (HrisLamaran::query()->whereIn('kandidat_id', array_map(fn ($r) => $r->kandidat_id, $rows))->get(['id', 'kandidat_id', 'lowongan_id', 'tahap']) as $x) {
            $terdaftar[$x->kandidat_id][] = ['lowongan_id' => $x->lowongan_id, 'lamaran_id' => $x->id, 'tahap' => $x->tahap];
        }
        $analisa = $this->analisa->untuk($rows);

        return array_map(fn (HrisLamaran $r) => ['lamaran_id' => $r->id, 'kandidat_id' => $r->kandidat_id, 'nama' => $r->kandidat_nama,
            'posisi' => $r->low_posisi, 'tahap' => $r->tahap, 'sumber' => $r->sumber, 'dibuat' => $r->created_at?->getTimestampMs(),
            'cv_terbaca' => trim((string) $r->teks_cv) !== '', 'ada_cv' => $r->cv_path !== null, 'berubah' => (int) $r->version,
            'terdaftar' => $terdaftar[$r->kandidat_id] ?? [], 'analisa' => $analisa[$r->id] ?? null], $rows);
    }
}
