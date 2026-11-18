<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKoreksiAbsen;

/**
 * A Pekerja Harian's own month of attendance (#427 phase 4): the approved
 * assignments with their kehadiran, punches and correction state, plus the
 * dadakan days that no assignment holds. Batched: one assignment read, one
 * punch read, one dadakan read, one correction read and one setting read.
 */
final class HrisDwRiwayatService
{
    public function __construct(
        private readonly DwService $dw,
        private readonly HrisDwKehadiranService $kehadiran,
        private readonly HrisDwKoreksiService $koreksi,
        private readonly HrisUpahHarianService $upah,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @return array<string,mixed> */
    public function bulan(string $principalId, ?string $bulan, ?int $nowMs = null): array
    {
        $dwId = HrisDwAkun::dwIdDari($principalId);
        if ($dwId === null) {
            throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
        }
        $hari = PunchRules::tglWib($nowMs ?? PunchRules::ms());
        $bulan = self::s($bulan) === '' ? substr($hari, 0, 7) : self::s($bulan);
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            throw new HrisError('validation_failed', 'Bulan butuh format YYYY-MM.', 422);
        }
        $dari = $bulan.'-01';
        $sampai = date('Y-m-t', strtotime($dari.' 12:00:00'));

        $daftar = $this->kehadiran->perkaya($this->dw->listAssignments(
            ['dwId' => $dwId, 'status' => ['DISETUJUI'], 'dari' => $dari, 'sampai' => $sampai]));
        $peta = $this->kehadiran->petaKetukan([$principalId], $dari, $sampai);
        $grup = HrisDwKehadiranService::kelompokDadakan($this->kehadiran->dadakanKetukan([$principalId], $dari, $sampai));

        $koreksiPerAjuan = [];
        foreach (HrisKoreksiAbsen::query()->where('user_id', $principalId)->whereBetween('tanggal_kerja', [$dari, $sampai])
            ->orderBy('created_at')->orderBy('id')->get() as $k) {
            $aj = HrisDwKoreksiService::ajuanDari($k);
            $lama = $koreksiPerAjuan[$aj] ?? null;
            // The open request wins, else the latest.
            if ($lama === null || $lama->status !== HrisKoreksiAbsen::MENUNGGU) {
                $koreksiPerAjuan[$aj] = $k;
            }
        }
        $senin = [];
        foreach ($daftar as $a) {
            $senin[HrisUpahHarianService::seninDari((string) $a['tgl'])] = true;
        }
        $lunas = $senin === [] ? [] : $this->upah->statusLunas($dwId, array_keys($senin));
        $batas = $this->koreksi->batasTanggal($hari);

        $rows = [];
        $ring = ['shift' => 0, 'hadir' => 0, 'telat' => 0, 'alfa' => 0, 'belum' => 0, 'lupa_pulang' => 0, 'dadakan' => 0];
        foreach ($daftar as $a) {
            $id = (string) $a['id'];
            $tgl = (string) $a['tgl'];
            $hadir = strtoupper(self::s($a['hadir'] ?? ''));
            $absen = $a['absen'] ?? null;
            $dadakan = false;
            foreach ($peta['ajuan'][$id] ?? [] as $k) {
                $dadakan = $dadakan || ! empty((is_array($k->info) ? $k->info : [])['dadakan']);
            }
            $k = $koreksiPerAjuan[$id] ?? null;
            $terbuka = $k !== null && $k->status === HrisKoreksiAbsen::MENUNGGU;
            $boleh = ! $terbuka && $tgl >= $batas && $tgl <= $hari
                && ($lunas[HrisUpahHarianService::seninDari($tgl)] ?? null) === null
                && HrisDwKoreksiService::jenisBoleh($a, $absen) !== [];
            $rows[] = ['ajuan_id' => $id, 'tgl' => $tgl, 'mulai' => (string) $a['m'], 'selesai' => (string) $a['s'],
                'divisi' => (string) $a['divisi'], 'posisi' => (string) $a['posisi'], 'hadir' => $hadir,
                'hadir_sumber' => (string) ($a['hadir_sumber'] ?? ''),
                'absen' => $absen === null ? null : ['masuk' => $absen['masuk'], 'pulang' => $absen['pulang'], 'lupa_pulang' => $absen['lupa_pulang']],
                'dadakan' => $dadakan, 'status_dadakan' => $dadakan ? 'DISAHKAN' : null,
                'koreksi' => $k === null ? null : ['id' => (string) $k->id, 'jenis' => HrisDwKoreksiService::jenisDari($k), 'status' => (string) $k->status],
                'boleh_koreksi' => $boleh];
            $ring['shift']++;
            $ring['hadir'] += $hadir === 'HADIR' ? 1 : 0;
            $ring['telat'] += $hadir === 'TELAT' ? 1 : 0;
            $ring['alfa'] += $hadir === 'ALFA' ? 1 : 0;
            $ring['belum'] += $hadir === '' && $tgl <= $hari ? 1 : 0;
            $ring['lupa_pulang'] += $absen !== null && $absen['lupa_pulang'] ? 1 : 0;
            $ring['dadakan'] += $dadakan ? 1 : 0;
        }
        // Dadakan days with no assignment behind them (waiting or rejected).
        foreach ($grup as $g) {
            $status = HrisDwKehadiranService::statusDadakan($g);
            if ($status === 'DISAHKAN') {
                continue;
            }
            $m = $g['MASUK'];
            $p = $g['PULANG'];
            $rows[] = ['ajuan_id' => null, 'tgl' => $g['tgl'], 'mulai' => '', 'selesai' => '', 'divisi' => '', 'posisi' => '',
                'hadir' => '', 'hadir_sumber' => '',
                'absen' => ['masuk' => $m ? PunchRules::jamWib((int) $m->waktu) : null,
                    'pulang' => $p ? PunchRules::jamWib((int) $p->waktu) : null,
                    'lupa_pulang' => $m !== null && $p === null && ! empty((is_array($m->info) ? $m->info : [])['lupa_pulang'])],
                'dadakan' => true, 'status_dadakan' => $status, 'koreksi' => null, 'boleh_koreksi' => false];
            $ring['dadakan']++;
        }
        usort($rows, fn (array $a, array $b) => [$b['tgl'], $b['mulai']] <=> [$a['tgl'], $a['mulai']]);

        return ['bulan' => $bulan, 'ringkasan' => $ring, 'rows' => $rows];
    }
}
