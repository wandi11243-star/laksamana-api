<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use Carbon\CarbonImmutable;

/**
 * HRD enters the attendance of a Pekerja Harian by hand: the worker had no
 * request (or never punched) but worked, and there is proof (a photo per punch).
 *
 * One call creates an approved shift (or reuses `ajuan_id`), the VALID MASUK
 * (+ PULANG) punches with their photos, and the kehadiran (HADIR, or TELAT with
 * the late minutes). Every entry is written to hris_audit (aksi
 * `dw_absen_manual`, ref_id = dw id) and read back as the per-person history.
 * Only Pekerja Harian are handled here; staff attendance is untouched.
 */
final class HrisDwAbsenManualService
{
    public const AKSI = 'dw_absen_manual';

    public function __construct(
        private readonly DwService $dw,
        private readonly HrisDwKehadiranService $kehadiran,
        private readonly HrisDwKoreksiService $koreksi,
        private readonly HrisLingkup $lingkup,
        private readonly HrisPeriodeKunci $periode,
        private readonly HrisAuditService $audit,
        private readonly HrisIzinAbsen $izin,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** HRD gate: DW module HRD, or HRIS HR. */
    public function assertBoleh(array $me, string $apa): void
    {
        if ($this->lingkup->isHr($me) || $this->dw->isHrd($me) || $this->izin->punya($me['id'] ?? '')) {
            return;
        }
        throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HRD.', 403);
    }

    /**
     * @param  array<string,mixed>  $in  dw_id, tgl, alasan, jam_masuk, foto_masuk, optional jam_pulang + foto_pulang,
     *                                   and either ajuan_id or divisi, posisi, mulai, selesai
     * @return array<string,mixed>
     */
    public function catat(array $me, array $in): array
    {
        $this->assertBoleh($me, 'Menambah absen manual');
        $by = self::s($me['name'] ?? '');
        $dwId = self::s($in['dw_id'] ?? '');
        $tgl = PunchRules::tglValid($in['tgl'] ?? '');
        $alasan = self::s($in['alasan'] ?? '');
        $jamMasuk = self::s($in['jam_masuk'] ?? '');
        $jamPulang = self::s($in['jam_pulang'] ?? '');
        if ($dwId === '' || $tgl === '' || $alasan === '' || PunchRules::jamKeMenit($jamMasuk) < 0) {
            throw new HrisError('validation_failed', 'Pekerja, tanggal, jam masuk dan alasan wajib diisi.', 422);
        }
        if ($jamPulang !== '' && PunchRules::jamKeMenit($jamPulang) < 0) {
            throw new HrisError('validation_failed', 'Jam pulang tidak valid.', 422);
        }
        // Attendance is entered after the day, never before: a shift may be planned weeks ahead, its attendance may not.
        if (self::tanggalBelumTerjadi($tgl)) {
            throw new HrisError('tanggal_masa_depan', 'Absen manual hanya untuk hari ini atau hari yang sudah lewat.', 422);
        }
        if (self::s($in['foto_masuk'] ?? '') === '' || ($jamPulang !== '' && self::s($in['foto_pulang'] ?? '') === '')) {
            throw new HrisError('foto_wajib', 'Foto absen wajib diunggah untuk setiap jam yang diisi.', 422);
        }
        $ajuanId = self::s($in['ajuan_id'] ?? '');
        if ($ajuanId === '' && (self::s($in['divisi'] ?? '') === '' || self::s($in['posisi'] ?? '') === ''
            || self::s($in['mulai'] ?? '') === '' || self::s($in['selesai'] ?? '') === '')) {
            throw new HrisError('validation_failed', 'Isi ajuan_id, atau divisi, posisi, mulai dan selesai untuk shift baru.', 422);
        }
        $this->periode->pastikanTerbuka($tgl);
        $this->koreksi->pastikanMingguBelumLunas($dwId, $tgl);
        $prinsipal = HrisDwAkun::principalId($dwId);

        $baru = false;
        $disetujuiSini = false;
        $id = $ajuanId;
        $foto = [];
        try {
            [$id, $baru, $disetujuiSini, $a] = $this->siapkanShift($dwId, $tgl, $ajuanId, $in, $by);
            $mulai = (string) $a['m'];
            $selesai = (string) $a['s'];
            $lintas = PunchRules::jamKeMenit($selesai) <= PunchRules::jamKeMenit($mulai);

            $waktuMasuk = $this->waktu($tgl, $jamMasuk);
            $waktuPulang = null;
            if ($jamPulang !== '') {
                $waktuPulang = $this->waktu($tgl, $jamPulang);
                if ($waktuPulang <= $waktuMasuk) {
                    $waktuPulang += 86400000; // clock-out after midnight
                }
            }

            $ids = (new HrisKetukan)->getConnection()->transaction(function () use (
                $prinsipal, $tgl, $id, $a, $mulai, $selesai, $lintas, $waktuMasuk, $waktuPulang, $in, $alasan, $by, &$foto
            ) {
                $ada = HrisKetukan::query()->where('user_id', $prinsipal)->where('tanggal_kerja', $tgl)
                    ->whereIn('arah', ['MASUK', 'PULANG'])->where('status', '!=', 'DITOLAK')->lockForUpdate()->get();
                $dipakai = $ada->first(function (HrisKetukan $k) use ($id) {
                    $info = is_array($k->info) ? $k->info : [];

                    return self::s($info['ajuan_id'] ?? '') === $id;
                });
                if ($dipakai !== null) {
                    throw new HrisError('sudah_ada_absen', 'Shift ini sudah punya absen. Gunakan koreksi absen untuk mengubahnya.', 422);
                }
                $blok = 1 + (int) $ada->max(fn (HrisKetukan $k) => (int) $k->blok);
                $nilai = function (string $arah, int $waktu, string $kunciFoto) use ($prinsipal, $tgl, $blok, $a, $mulai, $selesai, $lintas, $id, $alasan, $by, $in, &$foto): array {
                    $foto[$arah] = HrisAttendanceService::storePhoto($in[$kunciFoto] ?? null);

                    return [
                        'user_id' => $prinsipal, 'user_ulid' => null, 'tanggal_kerja' => $tgl, 'arah' => $arah, 'blok' => $blok,
                        'waktu' => $waktu, 'shift_kode' => mb_substr((string) $a['posisi'], 0, 32),
                        'shift_mulai' => $mulai, 'shift_selesai' => $selesai, 'lintas_hari' => $lintas,
                        'shift_sumber' => 'DW', 'dalam_shift' => true, 'status' => 'VALID',
                        'info' => ['ajuan_id' => $id, 'manual' => true, 'telat_menit' => 0],
                        'alasan_kru' => mb_substr($alasan, 0, 255),
                        'diputus_oleh' => mb_substr($by, 0, 120), 'diputus_at' => PunchRules::ms(),
                        'nota' => mb_substr('Dicatat manual oleh '.$by, 0, 255),
                        'foto_path' => $foto[$arah],
                        'lat' => 0, 'lng' => 0, 'akurasi_m' => 0,
                    ];
                };
                $out = [HrisKetukan::query()->create($nilai('MASUK', $waktuMasuk, 'foto_masuk'))->id];
                if ($waktuPulang !== null) {
                    $out[] = HrisKetukan::query()->create($nilai('PULANG', $waktuPulang, 'foto_pulang'))->id;
                }

                return $out;
            });

            $telat = max(0, PunchRules::menitWib($waktuMasuk) - PunchRules::jamKeMenit($mulai));
            $this->dw->setHadirOtomatis($id, $telat > 0 ? 'TELAT' : 'HADIR',
                'Manual · '.$by.' · masuk '.$jamMasuk.($jamPulang !== '' ? ', pulang '.$jamPulang : ''), false);
            $this->audit->record($by, self::AKSI, 'dw', $dwId, [
                'tgl' => $tgl, 'ajuan_id' => $id, 'shift_baru' => $baru, 'jam_masuk' => $jamMasuk,
                'jam_pulang' => $jamPulang === '' ? null : $jamPulang, 'telat_menit' => $telat,
                'alasan' => $alasan, 'ketukan' => $ids,
            ]);
        } catch (\Throwable $e) {
            foreach ($foto as $key) {
                HrisAttendanceService::deletePhoto($key);
            }
            $this->batalkanShift($id, $baru, $disetujuiSini, $by);
            throw $e;
        }

        return ['dw_id' => $dwId, 'tgl' => $tgl, 'ajuan_id' => $id, 'baru' => $baru,
            'hadir' => $telat > 0 ? 'TELAT' : 'HADIR', 'telat_menit' => $telat, 'ketukan' => $ids];
    }

    /**
     * Manual entries of one Pekerja Harian, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function riwayat(array $me, string $dwId): array
    {
        $this->assertBoleh($me, 'Melihat riwayat absen manual');

        return HrisAudit::query()->where('aksi', self::AKSI)->where('ref_tipe', 'dw')->where('ref_id', $dwId)
            ->orderByDesc('waktu')->limit(200)->get()->map(function (HrisAudit $r): array {
                $d = is_array($r->data) ? $r->data : [];

                return [
                    'waktu' => (int) $r->waktu, 'oleh' => (string) $r->aktor, 'tgl' => (string) ($d['tgl'] ?? ''),
                    'jam_masuk' => $d['jam_masuk'] ?? null, 'jam_pulang' => $d['jam_pulang'] ?? null,
                    'telat_menit' => (int) ($d['telat_menit'] ?? 0), 'alasan' => (string) ($d['alasan'] ?? ''),
                    'ketukan' => array_values((array) ($d['ketukan'] ?? [])),
                ];
            })->all();
    }

    /** True when `$tgl` (YYYY-MM-DD) is after today in WIB. */
    public static function tanggalBelumTerjadi(string $tgl, ?CarbonImmutable $sekarang = null): bool
    {
        return $tgl > ($sekarang ?? CarbonImmutable::now('Asia/Jakarta'))->setTimezone('Asia/Jakarta')->toDateString();
    }

    private function waktu(string $tgl, string $jam): int
    {
        try {
            return (int) CarbonImmutable::createFromFormat('Y-m-d H:i', $tgl.' '.$jam, 'Asia/Jakarta')->getTimestampMs();
        } catch (\Throwable) {
            throw new HrisError('validation_failed', 'Jam tidak valid.', 422);
        }
    }

    /**
     * @return array{0:string,1:bool,2:bool,3:array<string,mixed>} id, created here, approved here, the shift
     */
    private function siapkanShift(string $dwId, string $tgl, string $ajuanId, array $in, string $by): array
    {
        try {
            if ($ajuanId !== '') {
                $raw = $this->dw->ajuanById($ajuanId);
                if (! $raw || (string) $raw['dw_id'] !== $dwId || (string) $raw['tgl'] !== $tgl) {
                    throw new HrisError('validation_failed', 'Ajuan itu bukan milik pekerja dan tanggal ini.', 422);
                }
                if (! in_array($raw['status'], ['MENUNGGU', 'DISETUJUI'], true)) {
                    throw new HrisError('validation_failed', 'Ajuan berstatus '.$raw['status'].' dan tidak bisa dipakai.', 422);
                }
                $disetujui = false;
                if ($raw['status'] === 'MENUNGGU') {
                    $this->dw->decideAjuan($ajuanId, 'DISETUJUI', 'Disetujui saat absen dicatat manual', $by);
                    $disetujui = true;
                }

                return [$ajuanId, false, $disetujui, $this->dw->bentukAjuan($this->dw->ajuanById($ajuanId) ?? $raw)];
            }
            $r = $this->dw->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => $in['mulai'], 's' => $in['selesai'],
                'divisi' => $in['divisi'], 'posisi' => $in['posisi'],
                'catatan' => 'Dicatat manual oleh HRD, tanpa permintaan'], $by);
            if (! ($r['saved'] ?? false)) {
                throw new HrisError('overlap', 'Shift bertindih dengan jadwal yang sudah ada.', 422, $r['bentrok'] ?? []);
            }
            $id = (string) $r['row']['id'];
            $this->dw->decideAjuan($id, 'DISETUJUI', 'Dicatat manual oleh HRD', $by);

            return [$id, true, false, $this->dw->bentukAjuan($this->dw->ajuanById($id) ?? $r['row'])];
        } catch (HrisError $e) {
            throw $e;
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new HrisError('rejected', $e->getMessage(), 422);
        }
    }

    /** Undo siapkanShift(): a created shift turns BATAL, an approved one goes back to MENUNGGU. */
    private function batalkanShift(string $id, bool $baru, bool $disetujuiSini, string $by): void
    {
        try {
            if ($baru && $id !== '') {
                $this->dw->decideAjuan($id, 'BATAL', 'Pencatatan manual gagal', $by);
            } elseif ($disetujuiSini && $id !== '') {
                $this->dw->decideAjuan($id, 'MENUNGGU', '', $by);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
