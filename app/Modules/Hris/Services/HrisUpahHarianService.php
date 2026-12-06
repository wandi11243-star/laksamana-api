<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;

/**
 * Weekly pay for Pekerja Harian (daily workers / DW module).
 *
 * Reads approved shifts within Monday..Sunday, applies position tariffs
 * and long-shift bonuses, groups by destination account key (matching the
 * legacy Office Panel DW), and marks transfer status in dw_setting.bayarLunas.
 */
final class HrisUpahHarianService
{
    public function __construct(
        private readonly DwService $dw,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly HrisDwKehadiranService $kehadiran,
    ) {}

    /**
     * Shift length in hours, rounded to one decimal place (half up).
     * If end time <= start time, 1440 minutes (24h) are added for overnight shifts.
     */
    public static function durasiJam(string $m, string $s): float
    {
        $toMin = static function (string $v): int {
            $p = explode(':', trim($v));

            return ((int) ($p[0] ?? 0)) * 60 + ((int) ($p[1] ?? 0));
        };
        $a = $toMin($m);
        $b = $toMin($s);
        if ($b <= $a) {
            $b += 1440;
        }

        return round(($b - $a) / 6.0) / 10.0;
    }

    /**
     * Account destination key matching legacy Office DW byte-for-byte.
     * Normalized account number stripped of whitespace, dots, and hyphens.
     * Empty number falls back to KOSONG|<dwId>.
     */
    public static function kunciBayar(?array $p, string $dwId): string
    {
        $nomor = preg_replace('/[\s.\-]/', '', (string) ($p['bayar_nomor'] ?? ''));
        if ($nomor === '') {
            return 'KOSONG|'.$dwId;
        }
        $jenis = DwService::bayarJenisSah($p['bayar_jenis'] ?? '');

        return $jenis.'|'.mb_strtolower($nomor);
    }

    /**
     * Escape cell content for CSV download, preventing formula injection.
     */
    public static function csvEscape(mixed $v): string
    {
        $s = is_array($v) || is_object($v) ? '' : (string) $v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
            $s = "'".$s;
        }
        if (str_contains($s, ',') || str_contains($s, '"') || str_contains($s, "\n") || str_contains($s, "\r")) {
            return '"'.str_replace('"', '""', $s).'"';
        }

        return $s;
    }

    /**
     * Validate that the date string is a valid Monday (YYYY-MM-DD).
     */
    public static function assertSenin(string $senin): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $senin)) {
            throw new HrisError('validation_failed', 'Minggu harus diawali hari Senin (YYYY-MM-DD).', 422);
        }
        [$y, $m, $d] = explode('-', $senin);
        if (! checkdate((int) $m, (int) $d, (int) $y)) {
            throw new HrisError('validation_failed', 'Minggu harus diawali hari Senin (YYYY-MM-DD).', 422);
        }
        if (date('N', strtotime($senin.' 12:00:00')) !== '1') {
            throw new HrisError('validation_failed', 'Minggu harus diawali hari Senin (YYYY-MM-DD).', 422);
        }
    }

    private function assertBolehBaca(array $me): void
    {
        if (! $this->lingkup->isHr($me) && ! $this->dw->isHrd($me)) {
            throw new HrisError('forbidden', 'Upah harian hanya untuk HR.', 403);
        }
    }

    private function assertBolehTandai(array $me): void
    {
        if (! $this->dw->isHrd($me)) {
            throw new HrisError('forbidden', 'Menandai transfer hanya bisa dilakukan HRD Panel DW.', 403);
        }
    }

    /**
     * Weekly payment overview for a given Monday.
     */
    public function minggu(array $me, string $senin): array
    {
        $this->assertSenin($senin);
        $this->assertBolehBaca($me);

        return $this->hitungMinggu($me, $senin);
    }

    /**
     * Mark or unmark a transfer destination as completed.
     */
    public function tandai(array $me, string $senin, array $in): array
    {
        $this->assertSenin($senin);
        $this->assertBolehTandai($me);

        $kunci = trim((string) ($in['kunci'] ?? ''));
        $nyala = (bool) ($in['nyala'] ?? false);

        $data = $this->hitungMinggu($me, $senin);
        $found = false;
        foreach ($data['tujuan'] as $dest) {
            if ($dest['kunci'] === $kunci && $dest['total'] > 0) {
                $found = true;
                break;
            }
        }

        if (! $found) {
            throw new HrisError('validation_failed', 'Tujuan transfer tidak ada di minggu ini.', 422);
        }

        $by = (string) ($me['name'] ?? '');
        $this->dw->tandaiBayar($senin, $kunci, $nyala, $by);

        $this->audit->record(
            $by ?: (string) ($me['id'] ?? ''),
            $nyala ? 'upah_harian_ditandai' : 'upah_harian_batal_tandai',
            'dw_bayar',
            $senin,
            ['senin' => $senin, 'kunci' => $kunci, 'nyala' => $nyala]
        );

        $lunas = null;
        if ($nyala) {
            $cfg = $this->setting();
            $bayarLunas = is_array($cfg['bayarLunas'] ?? null) ? $cfg['bayarLunas'] : [];
            $lunas = $this->lunasDari($bayarLunas, $senin, $kunci);
        }

        return [
            'kunci' => $kunci,
            'nyala' => $nyala,
            'lunas' => $lunas,
        ];
    }

    /**
     * Generate weekly payment CSV download.
     */
    public function csv(array $me, string $senin): string
    {
        $this->assertSenin($senin);
        $this->assertBolehBaca($me);

        $data = $this->hitungMinggu($me, $senin);

        $baris = [
            'No,Jenis,Bank,Nomor,Atas nama,Untuk,Shift,Jumlah,Status',
        ];

        $no = 1;
        foreach ($data['tujuan'] as $dest) {
            if ($dest['total'] <= 0) {
                continue;
            }
            $untukNames = array_map(fn ($o) => (string) $o['nama'], $dest['orang']);
            $untuk = implode(', ', $untukNames);
            $status = $dest['lunas'] !== null ? 'Sudah ditransfer' : 'Belum';

            $baris[] = implode(',', [
                $no,
                self::csvEscape($dest['jenis']),
                self::csvEscape($dest['bank']),
                self::csvEscape($dest['nomor']),
                self::csvEscape($dest['atas_nama']),
                self::csvEscape($untuk),
                $dest['shift'],
                $dest['total'],
                self::csvEscape($status),
            ]);
            $no++;
        }

        return "\xEF\xBB\xBF".implode("\n", $baris)."\n";
    }

    private function setting(): array
    {
        $cfg = json_decode(json_encode($this->dw->setting()), true);
        if (! is_array($cfg)) {
            $cfg = [];
        }

        return $cfg;
    }

    private function lunasDari(array $bayarLunas, string $senin, string $kunci): ?array
    {
        $k = "$senin|$kunci";
        if (! isset($bayarLunas[$k])) {
            return null;
        }

        $item = (array) $bayarLunas[$k];

        return [
            'at' => (int) ($item['at'] ?? 0),
            'oleh' => (string) ($item['oleh'] ?? ''),
        ];
    }

    /**
     * Monday (YYYY-MM-DD) of the week that holds $tgl: the same Monday..Sunday
     * week the HR screen uses.
     */
    public static function seninDari(string $tgl): string
    {
        $t = strtotime($tgl.' 12:00:00');

        return date('Y-m-d', strtotime('-'.((int) date('N', $t) - 1).' days', $t));
    }

    /**
     * A Pekerja Harian's own pay for the week of $tgl (#427 phase 4). The
     * numbers come out of hitungMinggu() for that one DW, so they are exactly
     * what the HR "Upah harian" screen shows for them: no rule is re-derived.
     * Bank details and every other DW stay out of the answer.
     *
     * @return array{minggu:array{dari:string,sampai:string},total:int,shift_dibayar:int,rincian:array<int,array<string,mixed>>,status_bayar:string,catatan_bayar:?string}
     */
    public function upahSaya(string $dwId, string $tgl): array
    {
        $senin = self::seninDari($tgl);
        $data = $this->hitungMinggu(null, $senin, $dwId);
        $orang = null;
        foreach ($data['tujuan'] as $dest) {
            foreach ($dest['orang'] as $o) {
                if ($o['dw_id'] === $dwId) {
                    $orang = $o;
                }
            }
        }
        $rincian = array_map(fn (array $r) => ['ajuan_id' => $r['id'], 'tgl' => $r['tgl'], 'divisi' => $r['divisi'],
            'posisi' => $r['posisi'], 'mulai' => $r['m'], 'selesai' => $r['s'], 'jam' => $r['jam'], 'tarif' => $r['tarif'],
            'tambahan' => $r['tambahan'], 'jumlah' => $r['upah'], 'hadir' => $r['hadir'], 'dibayar' => $r['dibayar']],
            $orang['rincian'] ?? []);
        $total = (int) ($orang['total'] ?? 0);
        $lunas = $total > 0 ? ($this->statusLunas($dwId, [$senin])[$senin] ?? null) : null;

        return ['minggu' => ['dari' => $senin, 'sampai' => $data['sampai']], 'total' => $total,
            'shift_dibayar' => (int) ($orang['shift'] ?? 0), 'rincian' => $rincian,
            'status_bayar' => $lunas !== null ? 'LUNAS' : 'BELUM',
            // Only the date: who in HR ticked it is not the DW's business.
            'catatan_bayar' => $lunas !== null && $lunas['at'] > 0
                ? 'Ditransfer '.gmdate('Y-m-d', intdiv($lunas['at'], 1000) + 7 * 3600) : null];
    }

    /**
     * Transfer marks (dw_setting.bayarLunas) of the destination account of one DW
     * for several weeks, keyed by Monday: `{at,oleh}` or null. One setting read.
     *
     * @param  array<int,string>  $senin
     * @return array<string,?array{at:int,oleh:string}>
     */
    public function statusLunas(string $dwId, array $senin): array
    {
        $cfg = $this->setting();
        $bayarLunas = is_array($cfg['bayarLunas'] ?? null) ? $cfg['bayarLunas'] : [];
        $kunci = self::kunciBayar($this->dw->pekerjaById($dwId), $dwId);
        $out = [];
        foreach ($senin as $s) {
            $out[$s] = $this->lunasDari($bayarLunas, $s, $kunci);
        }

        return $out;
    }

    /**
     * @return array{id:string,jam:string,status:string,foto_url:?string}|null
     */
    private static function ringkasKetukan(?HrisKetukan $k): ?array
    {
        if ($k === null) {
            return null;
        }

        return [
            'id' => (string) $k->id,
            'jam' => PunchRules::jamWib((int) $k->waktu),
            'status' => (string) $k->status,
            'foto_url' => $k->foto_path ? "/api/v1/hris/punches/{$k->id}/photo" : null,
        ];
    }

    /** Minutes the clock-in came after the shift start (0 when on time or no punch). */
    private static function telatMenit(?HrisKetukan $masuk, string $mulai): int
    {
        $awal = PunchRules::jamKeMenit($mulai);
        if ($masuk === null || $awal < 0) {
            return 0;
        }

        return max(0, PunchRules::menitWib((int) $masuk->waktu) - $awal);
    }

    /** Worked minutes between clock-in and clock-out; null while either is missing. */
    private static function kerjaMenit(?HrisKetukan $masuk, ?HrisKetukan $pulang): ?int
    {
        if ($masuk === null || $pulang === null) {
            return null;
        }

        return max(0, (int) round(((int) $pulang->waktu - (int) $masuk->waktu) / 60000));
    }

    private function hitungMinggu(?array $me, string $senin, ?string $hanyaDw = null): array
    {
        $sampai = date('Y-m-d', strtotime($senin.' +6 days'));

        $rawAssignments = $this->dw->listAssignments([
            'status' => ['DISETUJUI'],
            'dari' => $senin,
            'sampai' => $sampai,
        ] + ($hanyaDw !== null ? ['dwId' => $hanyaDw] : []));

        $assignments = array_filter($rawAssignments, function (array $a) use ($senin, $sampai) {
            $status = (string) ($a['status'] ?? '');
            $tgl = (string) ($a['tgl'] ?? '');

            return $status === 'DISETUJUI' && $tgl >= $senin && $tgl <= $sampai;
        });

        $cfg = $this->setting();
        $tarifMap = is_array($cfg['tarif'] ?? null) ? $cfg['tarif'] : [];

        $jamDasar = (isset($cfg['jamDasar']) && is_numeric($cfg['jamDasar']) && ((float) $cfg['jamDasar']) > 0)
            ? (float) $cfg['jamDasar']
            : 6.0;

        $tambahanPanjang = (! array_key_exists('tambahanPanjang', $cfg) || $cfg['tambahanPanjang'] === null)
            ? 20000
            : max(0, (int) $cfg['tambahanPanjang']);

        $bayarLunas = is_array($cfg['bayarLunas'] ?? null) ? $cfg['bayarLunas'] : [];

        // In/out punches per assignment, so HR can audit the hours and photos behind each shift.
        $prinsipal = array_values(array_unique(array_map(
            static fn (array $a): string => HrisDwAkun::principalId((string) ($a['dwId'] ?? '')),
            array_values($assignments),
        )));
        $petaKetukan = $assignments === [] ? ['ajuan' => []] : $this->kehadiran->petaKetukan($prinsipal, $senin, $sampai);

        $workerCache = [];
        $tarifKosong = [];
        $workersData = [];

        foreach ($assignments as $a) {
            $dwId = (string) ($a['dwId'] ?? '');
            if (! isset($workerCache[$dwId])) {
                $workerCache[$dwId] = $this->dw->pekerjaById($dwId);
            }
            $p = $workerCache[$dwId];
            $workerNama = $p ? trim((string) ($p['nama'] ?? '')) : '(DW dihapus)';
            if ($workerNama === '') {
                $workerNama = '(DW dihapus)';
            }

            if (! isset($workersData[$dwId])) {
                $workersData[$dwId] = [
                    'dw_id' => $dwId,
                    'nama' => $workerNama,
                    'worker' => $p,
                    'shift' => 0,
                    'jam' => 0.0,
                    'total' => 0,
                    'alfa' => 0,
                    'belum' => 0,
                    'rincian' => [],
                ];
            }

            $hadirRaw = trim((string) ($a['hadir'] ?? ''));
            $hadirUpper = strtoupper($hadirRaw);
            $isAlfa = ($hadirUpper === 'ALFA');
            $isBelum = ($hadirRaw === '');
            $dibayar = ! $isAlfa;

            $hadir = $isAlfa ? 'ALFA' : ($isBelum ? '' : $hadirUpper);

            $m = (string) ($a['m'] ?? '00:00');
            $s = (string) ($a['s'] ?? '00:00');
            $posisi = (string) ($a['posisi'] ?? '');
            $durasi = self::durasiJam($m, $s);

            $tarifPosisi = isset($tarifMap[$posisi]) ? (int) $tarifMap[$posisi] : 0;
            $tambahan = ($durasi > $jamDasar) ? $tambahanPanjang : 0;
            $upah = $dibayar ? ($tarifPosisi + $tambahan) : 0;

            if ($dibayar && $tarifPosisi <= 0 && $posisi !== '') {
                $tarifKosong[$posisi] = true;
            }

            if ($isAlfa) {
                $workersData[$dwId]['alfa']++;
            } else {
                if ($isBelum) {
                    $workersData[$dwId]['belum']++;
                }
                $workersData[$dwId]['shift']++;
                $workersData[$dwId]['jam'] += $durasi;
                $workersData[$dwId]['total'] += $upah;
            }

            $workersData[$dwId]['rincian'][] = [
                'id' => (string) ($a['id'] ?? ''),
                'tgl' => (string) ($a['tgl'] ?? ''),
                'm' => $m,
                's' => $s,
                'divisi' => (string) ($a['divisi'] ?? ''),
                'posisi' => $posisi,
                'jam' => $durasi,
                'tarif' => $tarifPosisi,
                'tambahan' => $dibayar ? $tambahan : 0,
                'upah' => $upah,
                'hadir' => $hadir,
                'dibayar' => $dibayar,
                'diminta_oleh' => (string) ($a['dibuatOleh'] ?? ''),
                'telat_menit' => self::telatMenit($petaKetukan['ajuan'][(string) ($a['id'] ?? '')]['MASUK'] ?? null, $m),
                'kerja_menit' => self::kerjaMenit(
                    $petaKetukan['ajuan'][(string) ($a['id'] ?? '')]['MASUK'] ?? null,
                    $petaKetukan['ajuan'][(string) ($a['id'] ?? '')]['PULANG'] ?? null,
                ),
                'masuk' => self::ringkasKetukan($petaKetukan['ajuan'][(string) ($a['id'] ?? '')]['MASUK'] ?? null),
                'pulang' => self::ringkasKetukan($petaKetukan['ajuan'][(string) ($a['id'] ?? '')]['PULANG'] ?? null),
            ];
        }

        foreach ($workersData as &$wd) {
            $wd['jam'] = round($wd['jam'] * 10) / 10.0;
            usort($wd['rincian'], function ($a, $b) {
                $cmp = strcmp($a['tgl'], $b['tgl']);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcmp($a['m'], $b['m']);
            });
        }
        unset($wd);

        $destMap = [];
        foreach ($workersData as $dwId => $wd) {
            $p = $wd['worker'];
            $kunci = self::kunciBayar($p, $dwId);

            if (! isset($destMap[$kunci])) {
                $jenis = DwService::bayarJenisSah($p['bayar_jenis'] ?? '');
                $nomor = trim((string) ($p['bayar_nomor'] ?? ''));
                $bayarNama = trim((string) ($p['bayar_nama'] ?? ''));
                $atasNama = $bayarNama !== '' ? $bayarNama : $wd['nama'];
                $bank = ($jenis === 'BANK') ? trim((string) ($p['bayar_bank'] ?? '')) : '';

                $destMap[$kunci] = [
                    'kunci' => $kunci,
                    'jenis' => $jenis,
                    'bank' => $bank,
                    'nomor' => $nomor,
                    'atas_nama' => $atasNama,
                    'lengkap' => $nomor !== '',
                    'total' => 0,
                    'shift' => 0,
                    'lunas' => $this->lunasDari($bayarLunas, $senin, $kunci),
                    'orang' => [],
                ];
            }

            $destMap[$kunci]['total'] += $wd['total'];
            $destMap[$kunci]['shift'] += $wd['shift'];
            $destMap[$kunci]['orang'][] = [
                'dw_id' => $wd['dw_id'],
                'nama' => $wd['nama'],
                'shift' => $wd['shift'],
                'jam' => $wd['jam'],
                'total' => $wd['total'],
                'alfa' => $wd['alfa'],
                'belum' => $wd['belum'],
                'rincian' => $wd['rincian'],
            ];
        }

        foreach ($destMap as &$dest) {
            usort($dest['orang'], fn ($a, $b) => strcmp($a['nama'], $b['nama']));
        }
        unset($dest);

        $tujuanList = array_values($destMap);
        usort($tujuanList, function ($a, $b) {
            if ($a['total'] !== $b['total']) {
                return $b['total'] <=> $a['total'];
            }
            $labelA = $a['atas_nama'] ?: $a['kunci'];
            $labelB = $b['atas_nama'] ?: $b['kunci'];

            return strcmp($labelA, $labelB);
        });

        $ringkasanOrang = count($workersData);
        $ringkasanTransfer = 0;
        $ringkasanShift = 0;
        $ringkasanTotal = 0;
        $ringkasanSudahTransfer = 0;
        $ringkasanSisa = 0;
        $ringkasanAlfa = 0;
        $ringkasanBelumDikonfirmasi = 0;

        foreach ($workersData as $wd) {
            $ringkasanAlfa += $wd['alfa'];
            $ringkasanBelumDikonfirmasi += $wd['belum'];
        }

        foreach ($tujuanList as $dest) {
            $ringkasanTotal += $dest['total'];
            $ringkasanShift += $dest['shift'];
            if ($dest['total'] > 0) {
                $ringkasanTransfer++;
                if ($dest['lunas'] !== null) {
                    $ringkasanSudahTransfer++;
                } else {
                    $ringkasanSisa += $dest['total'];
                }
            }
        }

        $tarifKosongList = array_values(array_unique(array_keys($tarifKosong)));
        sort($tarifKosongList);

        $jamDasarOut = ((float) ((int) $jamDasar) === $jamDasar) ? (int) $jamDasar : $jamDasar;

        return [
            'senin' => $senin,
            'sampai' => $sampai,
            'boleh_tandai' => $me !== null && $this->dw->isHrd($me),
            'jam_dasar' => $jamDasarOut,
            'tambahan_panjang' => $tambahanPanjang,
            'tarif_kosong' => $tarifKosongList,
            'ringkasan' => [
                'orang' => $ringkasanOrang,
                'transfer' => $ringkasanTransfer,
                'shift' => $ringkasanShift,
                'total' => $ringkasanTotal,
                'sudah_transfer' => $ringkasanSudahTransfer,
                'sisa' => $ringkasanSisa,
                'alfa' => $ringkasanAlfa,
                'belum_dikonfirmasi' => $ringkasanBelumDikonfirmasi,
            ],
            'tujuan' => $tujuanList,
        ];
    }
}
