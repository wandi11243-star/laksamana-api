<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;

/**
 * "DW dadakan" (#427 phase 3): a Pekerja Harian who punched on a day with no
 * approved assignment. HRD validates it later, in its own queue (these punches
 * never show in the generic HR punch queue, so nobody approves one twice).
 *
 * Validating = an APPROVED assignment exists for that DW and day and the punches
 * are linked to it (`info.ajuan_id`). Pay then follows the existing rule
 * (HrisUpahHarianService reads the assignment); nothing here computes pay.
 * Only HRD validates: the DW module's HRD rule, or HRIS HR (lingkup `semua`).
 * Heads do not.
 */
final class HrisDwDadakanService
{
    /** Default window of the list and of the Kotak keputusan badge, in days (inclusive of today). */
    public const JENDELA_HARI = 31;

    /** Longest range the list accepts, in days. */
    public const MAKS_HARI = 93;

    public function __construct(
        private readonly DwService $dw,
        private readonly HrisDwKehadiranService $kehadiran,
        private readonly HrisAttendanceService $hadir,
        private readonly HrisLingkup $lingkup,
        private readonly HrisPeriodeKunci $periode,
        private readonly HrisAuditService $audit,
        private readonly HrisIzinAbsen $izin,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** HRD gate: DW module HRD, or HRIS HR. 403 `forbidden` otherwise. */
    public function assertBoleh(array $me, string $apa): void
    {
        if ($this->lingkup->isHr($me) || $this->dw->isHrd($me) || $this->izin->punya($me['id'] ?? '')) {
            return;
        }
        throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HRD.', 403);
    }

    // ------------------------------------------------------------------ list

    /**
     * @return array<int,array<string,mixed>> oldest day first
     */
    public function daftar(array $me, string $status = 'MENUNGGU', ?string $dari = null, ?string $sampai = null, ?int $nowMs = null): array
    {
        $this->assertBoleh($me, 'Melihat absen dadakan');
        $status = strtoupper(self::s($status)) ?: 'MENUNGGU';
        if (! in_array($status, ['MENUNGGU', 'SEMUA'], true)) {
            throw new HrisError('validation_failed', 'Status harus MENUNGGU atau SEMUA.', 422);
        }
        [$dari, $sampai] = $this->rentang($dari, $sampai, $nowMs);

        return $this->susun($dari, $sampai, $status, $nowMs ?? PunchRules::ms());
    }

    /** Waiting groups in the default window: the Kotak keputusan badge. */
    public function hitungMenunggu(array $me, ?int $nowMs = null): int
    {
        $this->assertBoleh($me, 'Melihat absen dadakan');
        [$dari, $sampai] = $this->rentang(null, null, $nowMs);
        $grup = HrisDwKehadiranService::kelompokDadakan($this->kehadiran->dadakanKetukan(null, $dari, $sampai));

        return count(array_filter($grup, fn (array $g) => HrisDwKehadiranService::statusDadakan($g) === 'MENUNGGU'));
    }

    /** @return array{0:string,1:string} */
    private function rentang(?string $dari, ?string $sampai, ?int $nowMs): array
    {
        $hari = PunchRules::tglWib($nowMs ?? PunchRules::ms());
        $sampai = self::s($sampai) === '' ? $hari : PunchRules::tglValid($sampai);
        $dari = self::s($dari) === '' ? gmdate('Y-m-d', strtotime($sampai.' UTC') - (self::JENDELA_HARI - 1) * 86400) : PunchRules::tglValid($dari);
        if ($dari === '' || $sampai === '') {
            throw new HrisError('validation_failed', 'dari & sampai harus YYYY-MM-DD.', 422);
        }
        if ($sampai < $dari) {
            [$dari, $sampai] = [$sampai, $dari];
        }
        if ((strtotime($sampai.' UTC') - strtotime($dari.' UTC')) / 86400 >= self::MAKS_HARI) {
            throw new HrisError('validation_failed', 'Rentang tanggal maksimal '.self::MAKS_HARI.' hari.', 422);
        }

        return [$dari, $sampai];
    }

    /** @return array<int,array<string,mixed>> */
    private function susun(string $dari, string $sampai, string $status, int $nowMs): array
    {
        $grup = HrisDwKehadiranService::kelompokDadakan($this->kehadiran->dadakanKetukan(null, $dari, $sampai));
        if ($status === 'MENUNGGU') {
            $grup = array_filter($grup, fn (array $g) => HrisDwKehadiranService::statusDadakan($g) === 'MENUNGGU');
        }
        if ($grup === []) {
            return [];
        }
        $dwIds = array_values(array_unique(array_map(fn (array $g) => (string) HrisDwAkun::dwIdDari($g['user_id']), $grup)));
        $pekerja = $this->dw->pekerjaByIds($dwIds);
        $tgls = array_column($grup, 'tgl');
        // ONE assignment read for the whole range (MENUNGGU ones of any date come along: filtered below).
        $ajuan = [];
        foreach ($this->dw->listAssignments(['status' => ['MENUNGGU', 'DISETUJUI'], 'dari' => min($tgls), 'sampai' => max($tgls)]) as $a) {
            $ajuan[(string) $a['dwId'].'|'.(string) $a['tgl']][] = $a;
        }
        $jamDasar = $this->jamDasarMenit();

        $out = [];
        foreach ($grup as $g) {
            $dwId = (string) HrisDwAkun::dwIdDari($g['user_id']);
            $p = $pekerja[$dwId] ?? [];
            $masuk = $g['MASUK'];
            $pulang = $g['PULANG'];
            $alasan = '';
            foreach ([$masuk, $pulang] as $k) {
                $alasan = $alasan !== '' ? $alasan : self::s($k?->alasan_kru ?? '');
            }
            $link = '';
            foreach ($g['rows'] as $k) {
                $info = is_array($k->info) ? $k->info : [];
                if ($k->status !== 'DITOLAK') {
                    $link = $link !== '' ? $link : self::s($info['ajuan_id'] ?? '');
                }
            }
            $hariItu = array_map(fn (array $a) => ['id' => (string) $a['id'], 'mulai' => (string) $a['m'], 'selesai' => (string) $a['s'],
                'divisi' => (string) $a['divisi'], 'posisi' => (string) $a['posisi'], 'status' => (string) $a['status'],
                'hadir' => (string) ($a['hadir'] ?? '')], $ajuan[$dwId.'|'.$g['tgl']] ?? []);
            $out[] = [
                'key' => $dwId.'|'.$g['tgl'],
                'dw_id' => $dwId,
                'nama' => self::s($p['nama'] ?? '') ?: $dwId,
                'hp' => self::s($p['no_hp'] ?? ''),
                'tgl' => $g['tgl'],
                'alasan' => $alasan,
                'masuk' => $masuk ? self::ringkas($masuk) : null,
                'pulang' => $pulang ? self::ringkas($pulang) : null,
                'lupa_pulang' => $masuk !== null && $pulang === null
                    && ((int) $masuk->waktu < $nowMs - 16 * 3600 * 1000 || ! empty(($masuk->info ?? [])['lupa_pulang'])),
                'status' => HrisDwKehadiranService::statusDadakan($g),
                'ajuan_id' => $link !== '' ? $link : null,
                'ajuan_hari_itu' => array_values($hariItu),
                'usulan' => self::usulan($masuk, $pulang, $jamDasar),
            ];
        }
        usort($out, fn (array $a, array $b) => [$a['tgl'], $a['masuk']['jam'] ?? '', $a['dw_id']] <=> [$b['tgl'], $b['masuk']['jam'] ?? '', $b['dw_id']]);

        return $out;
    }

    /** @return array{id:string,jam:string,status:string,dalam_area:bool,jarak_m:?int,wajah_cocok:?bool} */
    private static function ringkas(HrisKetukan $k): array
    {
        return ['id' => (string) $k->id, 'jam' => PunchRules::jamWib((int) $k->waktu), 'status' => (string) $k->status,
            'dalam_area' => (bool) $k->dalam_area,
            'jarak_m' => (int) $k->jarak_m >= 0 ? (int) $k->jarak_m : null,
            // No score = no enrolled face to compare with: unknown, not a mismatch.
            'wajah_cocok' => $k->skor_wajah === null ? null : (bool) $k->wajah_ok];
    }

    /** `jamDasar` of the DW setting, in minutes (hours, default 6). */
    private function jamDasarMenit(): int
    {
        $cfg = json_decode((string) json_encode($this->dw->setting()), true);
        $jam = is_array($cfg) && isset($cfg['jamDasar']) && is_numeric($cfg['jamDasar']) && (float) $cfg['jamDasar'] > 0
            ? (float) $cfg['jamDasar'] : 6.0;

        return (int) round($jam * 60);
    }

    /**
     * Suggested hours: MASUK rounded down and PULANG rounded up to 30 minutes;
     * without a PULANG, MASUK + jamDasar.
     *
     * @return array{mulai:string,selesai:string}
     */
    private static function usulan(?HrisKetukan $masuk, ?HrisKetukan $pulang, int $jamDasarMenit): array
    {
        $m = $masuk ? intdiv(PunchRules::menitWib((int) $masuk->waktu), 30) * 30 : null;
        $s = $pulang ? (int) (ceil(PunchRules::menitWib((int) $pulang->waktu) / 30) * 30) : null;
        if ($m === null) {
            $m = ($s ?? 0) - $jamDasarMenit;
        }
        if ($s === null) {
            $s = $m + $jamDasarMenit;
        }
        $jam = fn (int $x) => sprintf('%02d:%02d', intdiv(((($x % 1440) + 1440) % 1440), 60), ((($x % 1440) + 1440) % 1440) % 60);

        return ['mulai' => $jam($m), 'selesai' => $jam($s)];
    }

    // ----------------------------------------------------------------- write

    /**
     * Link the day's punches to an approved assignment and validate them.
     *
     * $in: `ajuan_id` (an existing assignment of that DW that day, MENUNGGU or
     * DISETUJUI; approved here when MENUNGGU) OR `divisi`, `posisi`, `mulai`,
     * `selesai`, optional `catatan` (a new DISETUJUI assignment).
     *
     * @param  array{dw_id:string,tgl:string,ajuan_id?:?string,divisi?:?string,posisi?:?string,mulai?:?string,selesai?:?string,catatan?:?string}  $in
     * @return array<string,mixed>
     */
    public function sahkan(array $me, array $in): array
    {
        $this->assertBoleh($me, 'Mengesahkan absen dadakan');
        $by = self::s($me['name'] ?? '');
        $dwId = self::s($in['dw_id'] ?? '');
        $tgl = PunchRules::tglValid($in['tgl'] ?? '');
        if ($dwId === '' || $tgl === '') {
            throw new HrisError('validation_failed', 'dw_id dan tgl (YYYY-MM-DD) wajib diisi.', 422);
        }
        $ajuanId = self::s($in['ajuan_id'] ?? '');
        if ($ajuanId === '' && (self::s($in['divisi'] ?? '') === '' || self::s($in['posisi'] ?? '') === ''
            || self::s($in['mulai'] ?? '') === '' || self::s($in['selesai'] ?? '') === '')) {
            throw new HrisError('validation_failed', 'Isi ajuan_id, atau divisi, posisi, mulai dan selesai untuk shift baru.', 422);
        }
        $this->periode->pastikanTerbuka($tgl);
        $prinsipal = HrisDwAkun::principalId($dwId);

        return (new HrisKetukan)->getConnection()->transaction(function () use ($by, $dwId, $tgl, $ajuanId, $in, $prinsipal) {
            $rows = $this->kunciKelompok($prinsipal, $tgl);
            $this->pastikanBisaDiputus($rows, $dwId, $tgl);
            $hidup = array_values(array_filter($rows, fn (HrisKetukan $k) => $k->status !== 'DITOLAK'));

            [$id, $baru, $disetujuiSini] = $this->siapkanShift($dwId, $tgl, $ajuanId, $in, $by);
            try {
                $nota = 'Dadakan, disahkan '.$by;
                $ketukan = [];
                foreach ($hidup as $k) {
                    $info = is_array($k->info) ? $k->info : [];
                    $info['ajuan_id'] = $id;
                    $info['dadakan'] = true;
                    $k->info = $info;
                    $k->save();
                    $k = $k->fresh();
                    if ($k->status === 'MENUNGGU') {
                        $out = $this->hadir->decide((string) $k->id, 'VALID', $nota, $by, (int) $k->version);
                        if (! $out['ok']) {
                            throw new HrisError('version_conflict', 'Absen ini baru saja diubah orang lain. Muat ulang lalu coba lagi.', 409);
                        }
                    } else {
                        $this->kehadiran->tandaiMasuk($k);
                    }
                    $ketukan[] = ['id' => (string) $k->id, 'arah' => (string) $k->arah, 'status' => 'VALID'];
                }
                // The kehadiran: HADIR with the dadakan note (a manual value stays).
                $masukJam = null;
                foreach ($hidup as $k) {
                    if ($k->arah === 'MASUK') {
                        $masukJam = PunchRules::jamWib((int) $k->waktu);
                    }
                }
                $this->dw->setHadirOtomatis($id, 'HADIR', 'Dadakan · '.($masukJam !== null ? 'Masuk '.$masukJam : 'Pulang '.PunchRules::jamWib((int) $hidup[0]->waktu)), false);
                $this->audit->record($by, 'dw_dadakan_disahkan', 'hris_ketukan', $dwId.'|'.$tgl,
                    ['ajuan_id' => $id, 'baru' => $baru, 'ketukan' => array_column($ketukan, 'id')]);
            } catch (\Throwable $e) {
                // The punches roll back with the transaction; undo what was written on the DW side.
                $this->batalkanShift($id, $baru, $disetujuiSini, $by);
                throw $e;
            }

            return ['key' => $dwId.'|'.$tgl, 'dw_id' => $dwId, 'tgl' => $tgl, 'ajuan_id' => $id, 'baru' => $baru,
                'hadir' => 'HADIR', 'ketukan' => $ketukan];
        });
    }

    /**
     * Reject the day's waiting punches. No assignment is created, so nothing is paid.
     *
     * @return array<string,mixed>
     */
    public function tolak(array $me, string $dwId, string $tgl, string $catatan): array
    {
        $this->assertBoleh($me, 'Menolak absen dadakan');
        $by = self::s($me['name'] ?? '');
        $dwId = self::s($dwId);
        $tgl = PunchRules::tglValid($tgl);
        $catatan = self::s($catatan);
        if ($dwId === '' || $tgl === '') {
            throw new HrisError('validation_failed', 'dw_id dan tgl (YYYY-MM-DD) wajib diisi.', 422);
        }
        if ($catatan === '') {
            throw new HrisError('validation_failed', 'Catatan penolakan wajib diisi.', 422);
        }
        $this->periode->pastikanTerbuka($tgl);

        return (new HrisKetukan)->getConnection()->transaction(function () use ($by, $dwId, $tgl, $catatan) {
            $rows = $this->kunciKelompok(HrisDwAkun::principalId($dwId), $tgl);
            $this->pastikanBisaDiputus($rows, $dwId, $tgl);
            $ketukan = [];
            foreach ($rows as $k) {
                if ($k->status !== 'MENUNGGU') {
                    continue;
                }
                $out = $this->hadir->decide((string) $k->id, 'DITOLAK', $catatan, $by, (int) $k->version);
                if (! $out['ok']) {
                    throw new HrisError('version_conflict', 'Absen ini baru saja diubah orang lain. Muat ulang lalu coba lagi.', 409);
                }
                $ketukan[] = ['id' => (string) $k->id, 'arah' => (string) $k->arah, 'status' => 'DITOLAK'];
            }
            $this->audit->record($by, 'dw_dadakan_ditolak', 'hris_ketukan', $dwId.'|'.$tgl, ['ketukan' => array_column($ketukan, 'id')]);

            return ['key' => $dwId.'|'.$tgl, 'dw_id' => $dwId, 'tgl' => $tgl, 'status' => 'DITOLAK', 'ketukan' => $ketukan];
        });
    }

    /**
     * The dadakan punches of one DW day, row-locked inside the caller's transaction.
     *
     * @return array<int,HrisKetukan>
     */
    private function kunciKelompok(string $prinsipal, string $tgl): array
    {
        $rows = HrisKetukan::query()->where('user_id', $prinsipal)->where('tanggal_kerja', $tgl)
            ->whereIn('arah', ['MASUK', 'PULANG'])->orderBy('waktu')->lockForUpdate()->get()->all();

        return array_values(array_filter($rows, fn (HrisKetukan $k) => HrisDwKehadiranService::adalahDadakan($k)));
    }

    /** 404 when there is nothing; 409 when already linked, already rejected, or already valid. @param array<int,HrisKetukan> $rows */
    private function pastikanBisaDiputus(array $rows, string $dwId, string $tgl): void
    {
        if ($rows === []) {
            throw new HrisError('not_found', 'Tidak ada absen dadakan untuk pekerja dan tanggal itu.', 404);
        }
        $g = HrisDwKehadiranService::kelompokDadakan($rows);
        $g = reset($g);
        $status = HrisDwKehadiranService::statusDadakan($g);
        if ($status === 'DISAHKAN') {
            throw new HrisError('sudah_disahkan', 'Absen dadakan ini sudah disahkan.', 409);
        }
        if ($status === 'DITOLAK') {
            throw new HrisError('sudah_ditolak', 'Absen dadakan ini sudah ditolak.', 409);
        }
    }

    /**
     * Find or create the DISETUJUI assignment the punches are linked to.
     *
     * @return array{0:string,1:bool,2:bool} id, created here, approved here
     */
    private function siapkanShift(string $dwId, string $tgl, string $ajuanId, array $in, string $by): array
    {
        try {
            if ($ajuanId !== '') {
                $a = $this->dw->ajuanById($ajuanId);
                if (! $a || (string) $a['dw_id'] !== $dwId || (string) $a['tgl'] !== $tgl) {
                    throw new HrisError('validation_failed', 'Ajuan itu bukan milik pekerja dan tanggal ini.', 422);
                }
                if (! in_array($a['status'], ['MENUNGGU', 'DISETUJUI'], true)) {
                    throw new HrisError('validation_failed', 'Ajuan berstatus '.$a['status'].' dan tidak bisa dipakai untuk mengesahkan.', 422);
                }
                $disetujui = false;
                if ($a['status'] === 'MENUNGGU') {
                    $this->dw->decideAjuan($ajuanId, 'DISETUJUI', 'Disahkan dari absen dadakan', $by);
                    $disetujui = true;
                }

                return [$ajuanId, false, $disetujui];
            }
            $catatan = self::s($in['catatan'] ?? '') ?: 'Dadakan, disahkan dari absen';
            $r = $this->dw->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => $in['mulai'], 's' => $in['selesai'],
                'divisi' => $in['divisi'], 'posisi' => $in['posisi'], 'catatan' => $catatan], $by);
            if (! ($r['saved'] ?? false)) {
                throw new HrisError('overlap', 'Shift bertindih dengan jadwal yang sudah ada.', 422, $r['bentrok'] ?? []);
            }
            $id = (string) $r['row']['id'];
            $this->dw->decideAjuan($id, 'DISETUJUI', 'Disahkan dari absen dadakan', $by);

            return [$id, true, false];
        } catch (HrisError $e) {
            throw $e;
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            // The DW module's own rule messages (tidak aktif, jam kosong, ...), as 422.
            throw new HrisError('rejected', $e->getMessage(), 422);
        }
    }

    /** Undo siapkanShift(): a created assignment turns BATAL (kept as history), an approved one goes back to MENUNGGU. */
    private function batalkanShift(string $id, bool $baru, bool $disetujuiSini, string $by): void
    {
        try {
            if ($baru) {
                $this->dw->decideAjuan($id, 'BATAL', 'Pengesahan dadakan gagal', $by);
            } elseif ($disetujuiSini) {
                $this->dw->decideAjuan($id, 'MENUNGGU', '', $by);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
