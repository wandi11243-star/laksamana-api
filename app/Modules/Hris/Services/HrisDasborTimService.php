<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\OfficeAccess;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Support\Divisi;
use App\Support\Modules;
use Carbon\CarbonImmutable;

final class HrisDasborTimService
{
    public function __construct(private readonly HrisLingkup $lingkup, private readonly OfficeAccess $access) {}

    public function ringkasan(array $me, ?string $kodeDivisi, string $jenis): array
    {
        $id = trim((string) ($me['id'] ?? ''));
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin($id)) {
            throw new HrisError('forbidden', 'Dasbor Tim hanya bisa dibaca HR atau superadmin.', 403);
        }
        $jenis = strtoupper($jenis);
        if (! in_array($jenis, ['SEMUA', 'KARYAWAN', 'PEKERJA_HARIAN'], true)) {
            throw new HrisError('validation_failed', 'Jenis tidak dikenal.', 422);
        }
        $today = PunchRules::tglWib(PunchRules::ms());
        $divisions = HrisDivisi::query()->where('aktif', true)->orderBy('nama')->get(['id', 'kode', 'nama']);
        if ($kodeDivisi !== null && ! $divisions->contains(fn ($d) => $d->kode === $kodeDivisi)) {
            throw new HrisError('validation_failed', 'Divisi tidak dikenal.', 422);
        }
        $divisionIds = $kodeDivisi === null ? null : $divisions->firstWhere('kode', $kodeDivisi)?->id;
        $rows = $jenis === 'PEKERJA_HARIAN' ? collect() : HrisKaryawan::query()
            ->where(fn ($q) => $q->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>', $today))
            ->when($divisionIds, fn ($q) => $q->where('divisi_id', $divisionIds))->with(['jabatan.level'])->get();
        $levels = HrisJabatanLevel::query()->where('aktif', true)->orderByDesc('urutan')->get(['id', 'nama']);
        $counts = ['gender' => ['L' => 0, 'P' => 0, 'KOSONG' => 0], 'lama' => ['LT1' => 0, '1_3' => 0, '3_5' => 0, 'GT5' => 0, 'BELUM_KERJA' => 0, 'KOSONG' => 0], 'status' => array_fill_keys(['TETAP', 'KONTRAK', 'PROBATION', 'MAGANG', 'PEKERJA_HARIAN', 'KOSONG'], 0)];
        $job = array_fill_keys($levels->pluck('id')->all(), 0) + ['PEKERJA_HARIAN' => 0, 'KOSONG' => 0];
        $months = [];
        foreach ($rows as $row) {
            $counts['gender'][in_array($row->jenis_kelamin, ['L', 'P'], true) ? $row->jenis_kelamin : 'KOSONG']++;
            $start = $row->tanggal_gabung?->format('Y-m-d');
            $this->bucketService($counts['lama'], $months, $start, $today);
            $key = $row->status_kerja && isset($counts['status'][$row->status_kerja]) ? $row->status_kerja : 'KOSONG';
            $counts['status'][$key]++;
            $levelId = $row->jabatan?->level_id;
            $job[$levelId && isset($job[$levelId]) ? $levelId : 'KOSONG']++;
        }
        $dwError = false;
        if ($jenis !== 'KARYAWAN') {
            try {
                $db = Modules::db('dw');
                $key = DwService::onCore() ? 'legacy_id' : 'id';
                $people = $db->select("SELECT `$key` AS id,gender,divisi FROM dw_pekerja WHERE status='AKTIF'");
                $started = [];
                // Only shifts already worked count: an approved future shift is not a first working day yet.
                foreach ($db->select("SELECT dw_id,MIN(tgl) AS awal FROM dw_ajuan WHERE status='DISETUJUI' AND tgl <= ? GROUP BY dw_id", [$today]) as $worked) {
                    $started[(string) $worked->dw_id] = $worked->awal;
                }
                // DW divisi values may contain comma-separated shift names (e.g. floor,bar), not HRIS codes.
                foreach ($people as $person) {
                    if ($kodeDivisi !== null && ! $this->dwMatches((string) $person->divisi, $kodeDivisi, $divisions->firstWhere('kode', $kodeDivisi)?->nama ?? '')) {
                        continue;
                    }
                    $gender = self::genderPekerjaHarian((string) $person->gender);
                    $counts['gender'][$gender]++;
                    $first = $started[(string) $person->id] ?? null;
                    $date = $first ? (is_numeric($first) ? CarbonImmutable::createFromTimestamp((int) $first)->setTimezone('Asia/Jakarta')->format('Y-m-d') : substr((string) $first, 0, 10)) : null;
                    if ($date === null) {
                        $counts['lama']['BELUM_KERJA']++;
                    } else {
                        $this->bucketService($counts['lama'], $months, $date, $today);
                    }
                    $job['PEKERJA_HARIAN']++;
                    $counts['status']['PEKERJA_HARIAN']++;
                }
            } catch (\Throwable) {
                $dwError = true;
            }
        }
        if ($jenis === 'KARYAWAN') {
            $counts['status']['PEKERJA_HARIAN'] = 0;
            $job['PEKERJA_HARIAN'] = 0;
        }
        $labels = ['LT1' => '< 1 tahun', '1_3' => '1 sampai 3 tahun', '3_5' => '3 sampai 5 tahun', 'GT5' => '> 5 tahun', 'BELUM_KERJA' => 'Belum pernah kerja', 'KOSONG' => 'Belum diisi'];
        $total = array_sum($counts['gender']);
        $staff = $jenis === 'PEKERJA_HARIAN' ? 0 : $rows->count();
        $daily = $jenis === 'KARYAWAN' ? 0 : $counts['status']['PEKERJA_HARIAN'];

        return ['per_tanggal' => $today, 'divisi' => $kodeDivisi, 'jenis' => $jenis, 'pilihan_divisi' => $divisions->reject(fn ($d) => $d->kode === Divisi::NONSHIFT)->map(fn ($d) => ['kode' => $d->kode, 'nama' => $d->nama])->values()->all(), 'aktif' => ['total' => $total, 'karyawan' => $staff, 'pekerja_harian' => $daily],
            'gender' => [['kunci' => 'L', 'label' => 'Laki-laki', 'jumlah' => $counts['gender']['L']], ['kunci' => 'P', 'label' => 'Perempuan', 'jumlah' => $counts['gender']['P']], ['kunci' => 'KOSONG', 'label' => 'Belum diisi', 'jumlah' => $counts['gender']['KOSONG']]],
            'lama_kerja' => ['kelompok' => array_map(fn ($k) => ['kunci' => $k, 'label' => $labels[$k], 'jumlah' => $counts['lama'][$k]], array_keys($labels)), 'rata_rata_bulan' => $months ? (int) round(array_sum($months) / count($months)) : null],
            'job_level' => array_merge($levels->map(fn ($l) => ['kunci' => (string) $l->id, 'label' => $l->nama, 'jumlah' => $job[$l->id] ?? 0])->all(), [['kunci' => 'PEKERJA_HARIAN', 'label' => 'Pekerja Harian', 'jumlah' => $job['PEKERJA_HARIAN']], ['kunci' => 'KOSONG', 'label' => 'Tanpa jabatan', 'jumlah' => $job['KOSONG']]]),
            'status_kerja' => array_map(fn ($k, $label) => ['kunci' => $k, 'label' => $label, 'jumlah' => $counts['status'][$k]], array_keys(['TETAP' => 'Tetap', 'KONTRAK' => 'Kontrak', 'PROBATION' => 'Probation', 'MAGANG' => 'Magang', 'PEKERJA_HARIAN' => 'Pekerja Harian', 'KOSONG' => 'Belum diisi']), array_values(['TETAP' => 'Tetap', 'KONTRAK' => 'Kontrak', 'PROBATION' => 'Probation', 'MAGANG' => 'Magang', 'PEKERJA_HARIAN' => 'Pekerja Harian', 'KOSONG' => 'Belum diisi'])), 'peringatan' => $dwError ? ['Data Pekerja Harian tidak bisa dibaca.'] : []];
    }

    private function bucketService(array &$buckets, array &$months, ?string $start, string $today): void
    {
        if (! $start) {
            $buckets['KOSONG']++;

            return;
        }
        $date = CarbonImmutable::parse($start);
        $now = CarbonImmutable::parse($today);
        $month = (int) $date->diffInMonths($now);
        $months[] = $month;
        $key = $month < 12 ? 'LT1' : ($month < 36 ? '1_3' : ($month < 60 ? '3_5' : 'GT5'));
        $buckets[$key]++;
    }

    public static function genderPekerjaHarian(string $value): string
    {
        return match (mb_strtolower(trim($value))) {
            'l','pria','laki-laki','laki laki' => 'L', 'p','wanita','perempuan' => 'P', default => 'KOSONG'
        };
    }

    private function dwMatches(string $value, string $kode, string $nama): bool
    {
        $parts = array_map(fn ($x) => mb_strtolower(trim($x)), preg_split('/[,;|]/', $value) ?: []);

        return in_array(mb_strtolower($kode), $parts, true) || in_array(mb_strtolower($nama), $parts, true);
    }
}
