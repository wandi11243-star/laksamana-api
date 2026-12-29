<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKalender;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Models\HrisWawancara;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The PWA "Perlu perhatian" box: computed on GET /hris/me/today, no push,
 * no scheduler, no stored state. Each item is
 * {kode, judul, pesan, layar, tingkat: 'info'|'penting'}.
 *
 * Time-based checks take an optional $nowMs so tests run on fixed instants;
 * production passes null (server time).
 */
final class HrisPerhatianService
{
    /** Contract and document reminders start this many days before the end date. */
    public const PENGINGAT_HARI = 30;

    /** At or below this many days the contract reminder is `penting`. */
    public const MENDESAK_HARI = 14;

    public function __construct(
        private readonly HrisAttendanceService $hadir,
        private readonly HrisSettingsService $settings,
        private readonly HrisBalanceService $saldo,
        private readonly HrisLingkup $lingkup,
        private readonly JadwalService $jadwal,
        private readonly HrisRosterKelengkapanService $rosterKelengkapan,
        private readonly HrisRekapAbsensiService $rekap,
        private readonly HrisPayrollRunService $payroll,
        private readonly HrisKontrakService $kontrak,
        private readonly HrisDokumenService $dokumen,
        private readonly HrisKaryawanService $karyawan,
        private readonly HrisDelegasiService $delegasi,
        private readonly HrisDwKehadiranService $dwAbsen,
        private readonly HrisPeriodeKunci $periode,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /**
     * @return array<int,array{kode:string,judul:string,pesan:string,layar:string,tingkat:string}>
     */
    public function untuk(array $me, ?int $nowMs = null): array
    {
        $uid = self::s($me['id'] ?? '');
        if ($uid === '') {
            return [];
        }
        $now = $nowMs ?? PunchRules::ms();
        $tgl = PunchRules::tglWib($now);
        $menit = PunchRules::menitWib($now);
        $out = [];
        $uid = self::s($me['id'] ?? '');
        if ($this->lingkup->isHr($me)) {
            $hariIni = new \DateTimeImmutable($tgl.' 00:00:00', new \DateTimeZone('Asia/Jakarta'));
            $mulaiHari = (int) $hariIni->setTimezone(new \DateTimeZone('UTC'))->format('U') * 1000;
            $akhirHari = (int) $hariIni->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('U') * 1000;
            $wawancaraHariIni = HrisWawancara::query()->where('status', 'TERJADWAL')
                ->where('mulai_at', '>=', $mulaiHari)->where('mulai_at', '<', $akhirHari)->count();
            if ($wawancaraHariIni > 0) {
                $out[] = ['kode' => 'wawancara_hari_ini', 'judul' => 'Wawancara hari ini',
                    'pesan' => "{$wawancaraHariIni} wawancara atau coba kerja hari ini.",
                    'layar' => '/kelola/rekrutmen/lamaran', 'tingkat' => 'info'];
            }
            $pending = HrisPermintaanTenaga::query()->where('status', 'MENUNGGU_HR')->count();
            if ($pending > 0) {
                $out[] = ['kode' => 'permintaan_menunggu', 'judul' => 'Permintaan tenaga menunggu pemeriksaan', 'pesan' => "{$pending} permintaan perlu diperiksa HR.", 'layar' => '/kelola/rekrutmen/kebutuhan', 'tingkat' => 'penting'];
            }
            $draft = HrisLowongan::query()->where('status', 'DRAF')->count();
            if ($draft > 0) {
                $out[] = ['kode' => 'lowongan_draf', 'judul' => 'Lowongan siap dilengkapi', 'pesan' => "{$draft} draf lowongan belum diterbitkan.", 'layar' => '/kelola/rekrutmen/lowongan', 'tingkat' => 'info'];
            }
            $baru = HrisLamaran::query()
                ->join('hris_lowongan', 'hris_lowongan.id', '=', 'hris_lamaran.lowongan_id')
                ->whereIn('hris_lowongan.status', ['DRAF', 'BUKA'])
                ->where('hris_lamaran.tahap', 'BARU')->count();
            if ($baru > 0) {
                $out[] = ['kode' => 'lamaran_baru', 'judul' => 'Lamaran baru belum dicek', 'pesan' => "{$baru} lamaran baru menunggu dicek.", 'layar' => '/kelola/rekrutmen/lamaran', 'tingkat' => 'info'];
            }
            $website = HrisLamaranService::jumlahWebsiteBaru();
            if ($website > 0) {
                $out[] = ['kode' => 'lamaran_website_baru', 'judul' => 'Lamaran baru dari website', 'pesan' => "{$website} lamaran baru dari website belum ditinjau.",
                    'layar' => '/kelola/rekrutmen/lamaran?tahap=BARU&sumber=WEBSITE', 'tingkat' => 'info'];
            }
        }
        if ($this->lingkup->isPenyetujuRekrutmen($me)) {
            $menunggu = HrisPermintaanTenaga::query()->where('status', 'MENUNGGU_SETUJU')->count();
            if ($menunggu > 0) {
                $out[] = ['kode' => 'permintaan_menunggu', 'judul' => 'Permintaan tenaga menunggu persetujuan', 'pesan' => "{$menunggu} permintaan perlu keputusan Anda.", 'layar' => '/permintaan-tenaga', 'tingkat' => 'penting'];
            }
        }
        // A DW is reminded to punch only once HR switched DW punching on.
        $tanpaAbsen = HrisDwAkun::dwIdDari($uid) !== null && ! $this->dwAbsen->menyala($now);
        foreach ([$tanpaAbsen ? null : $this->belumMasuk($uid, $tgl, $menit),
            $tanpaAbsen ? null : $this->belumPulang($uid, $tgl, $menit),
            HrisDwAkun::dwIdDari($uid) === null ? $this->kemarinTanpaAbsen($uid, $tgl, $now) : null,
            $this->phSegeraHangus($uid, $tgl),
            $this->pengajuanMenunggu($me),
            $this->pemeriksaanPayroll($me),
            $this->putusanTerbaru($uid, $now),
        ] as $item) {
            if ($item !== null) {
                $out[] = $item;
            }
        }
        $heads = $this->lingkup->headDivisi($me);
        if ($heads !== []) {
            $day = (int) substr($tgl, 8, 2);
            $startDay = (int) $this->settings->get('rosterHariMulai', 20);
            $target = $day >= $startDay
                ? date('Y-m', strtotime(substr($tgl, 0, 7).'-01 +1 month'))
                : substr($tgl, 0, 7);
            $summary = $this->rosterKelengkapan->ringkasan($target, $heads);
            if ($tgl >= $summary['mulai']) {
                foreach ($summary['divisi'] as $d) {
                    if ($d['selesai'] !== null) {
                        continue;
                    }
                    $late = $tgl > $summary['tenggat'];
                    $pesan = $late
                        ? "Lewat tenggat {$summary['tenggat']} {$d['persen']}% terisi."
                        : "{$d['persen']}% terisi, {$d['sel_kosong']} sel kosong. Tenggat {$summary['tenggat']}.";
                    $out[] = ['kode' => 'roster_bulan_depan', 'judul' => 'Isi roster '.self::namaBulan($target).' · '.$d['divisi'],
                        'pesan' => $pesan, 'layar' => '/kelola/roster?bulan='.$target.'&divisi='.$d['kode'],
                        'tingkat' => $late ? 'penting' : 'info'];
                }
            }
        }
        if ($this->lingkup->isHr($me)) {
            foreach ($this->alpaTraining($tgl) as $item) {
                $out[] = $item;
            }
            $cutiKurang = $this->cutiDataKurang($tgl);
            if ($cutiKurang !== null) {
                $out[] = $cutiKurang;
            }
            foreach ($this->kontrakDokumen($tgl) as $item) {
                $out[] = $item;
            }
            foreach ($this->kepalaCutiTanpaWakil($tgl) as $item) {
                $out[] = $item;
            }
        }
        foreach ($this->mewakiliKepala($uid, $tgl) as $item) {
            $out[] = $item;
        }

        return $out;
    }

    /**
     * F12, for the wakil: one info item per active delegation. Reminder
     * only, so a failure must not break the main screen.
     *
     * @return array<int,array{kode:string,judul:string,pesan:string,layar:string,tingkat:string}>
     */
    private function mewakiliKepala(string $uid, string $tgl): array
    {
        try {
            $rows = $this->delegasi->aktifUntukWakil($uid, $tgl);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $d) {
            $out[] = ['kode' => 'mewakili_kepala', 'judul' => 'Kamu mewakili Kepala Divisi',
                'pesan' => "Kamu mewakili {$d['kepala_nama']} ({$d['divisi_nama']}) sampai "
                    .HrisAttendanceService::tglIndo($d['sampai']).'. Persetujuan divisi ini masuk ke antreanmu.',
                'layar' => '/persetujuan', 'tingkat' => 'info'];
        }

        return $out;
    }

    /**
     * F12, for HR: heads on approved leave today or within 3 days whose
     * Divisi has no wakil covering those days, so its approvals reach HR.
     *
     * @return array<int,array{kode:string,judul:string,pesan:string,layar:string,tingkat:string}>
     */
    private function kepalaCutiTanpaWakil(string $tgl): array
    {
        try {
            $rows = $this->delegasi->kepalaCutiTanpaWakil($tgl, 3);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['kode' => 'kepala_cuti_tanpa_wakil', 'judul' => 'Kepala cuti tanpa wakil',
                'pesan' => "{$r['nama']} ({$r['divisi_nama']}) cuti ".self::rentangPendek($r['dari'], $r['sampai'])
                    ." tanpa wakil. Persetujuan {$r['divisi_nama']} akan masuk ke HR.",
                'layar' => '/kelola/delegasi', 'tingkat' => 'info'];
        }

        return $out;
    }

    /** "18–20 Nov" within a month, "28 Nov–2 Des" across months, one day as "18 Nov". */
    private static function rentangPendek(string $dari, string $sampai): string
    {
        $bulan = HrisRequestService::BULAN_ID;
        $a = strtotime($dari.' 12:00:00 UTC');
        $b = strtotime($sampai.' 12:00:00 UTC');
        $ta = gmdate('j', $a).' '.$bulan[(int) gmdate('n', $a) - 1];
        $tb = gmdate('j', $b).' '.$bulan[(int) gmdate('n', $b) - 1];
        if ($dari === $sampai) {
            return $ta;
        }
        if (gmdate('Y-n', $a) === gmdate('Y-n', $b)) {
            return gmdate('j', $a).'–'.$tb;
        }

        return $ta.'–'.$tb;
    }

    /**
     * HR only (F13): contracts about to end or past their end without a
     * decision, incomplete contract data, the 5-year PKWT limit, and expiring
     * documents. Reminder only, so a failure must not break the main screen.
     *
     * @return array<int,array{kode:string,judul:string,pesan:string,layar:string,tingkat:string}>
     */
    private function kontrakDokumen(string $tgl): array
    {
        try {
            $t = $this->kontrak->temuan($tgl);
            $dok = $this->dokumen->temuan($tgl);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $layar = '/kelola/karyawan?saring=kontrak';
        $label = ['PROBATION' => 'masa percobaan', 'PKWT' => 'kontrak', 'MAGANG' => 'magang'];
        $out = [];

        $habis = $t['kontrak_segera_habis'];
        if ($habis !== []) {
            $n = count($habis);
            $dekat = $habis[0];
            $sisa = (int) round((strtotime($dekat['akhir'].' 12:00:00 UTC') - strtotime($tgl.' 12:00:00 UTC')) / 86400);
            $out[] = ['kode' => 'kontrak_segera_habis', 'judul' => 'Kontrak segera berakhir',
                'pesan' => "{$n} kontrak berakhir dalam ".self::PENGINGAT_HARI.' hari. Terdekat: '
                    .$this->karyawan->nama($dekat['user_id']).', '.HrisAttendanceService::tglIndo($dekat['akhir'])
                    .' ('.($label[$dekat['jenis']] ?? 'kontrak').').',
                'layar' => $layar, 'tingkat' => $sisa <= self::MENDESAK_HARI ? 'penting' : 'info'];
        }
        $lewat = count($t['kontrak_lewat']);
        if ($lewat > 0) {
            $out[] = ['kode' => 'kontrak_lewat', 'judul' => 'Kontrak lewat tanggal akhir',
                'pesan' => "{$lewat} kontrak sudah lewat tanggal akhir dan belum diputuskan: perpanjang, angkat tetap, atau akhiri.",
                'layar' => $layar, 'tingkat' => 'penting'];
        }
        $kurang = count($t['kontrak_data_kurang']);
        if ($kurang > 0) {
            $out[] = ['kode' => 'kontrak_data_kurang', 'judul' => 'Data kontrak belum lengkap',
                'pesan' => "{$kurang} karyawan belum punya status kerja atau tanggal akhir kontrak. Lengkapi lewat tab Kontrak.",
                'layar' => $layar, 'tingkat' => 'info'];
        }
        $batas = $t['pkwt_batas'];
        if ($batas !== []) {
            $lampau = count(array_filter($batas, fn (array $x) => $x['lewat']));
            $dekat = count($batas) - $lampau;
            $bagian = [];
            if ($lampau > 0) {
                $bagian[] = "{$lampau} karyawan sudah melewati batas 5 tahun PKWT";
            }
            if ($dekat > 0) {
                $bagian[] = "{$dekat} karyawan mendekati batas 5 tahun PKWT";
            }
            $out[] = ['kode' => 'pkwt_batas', 'judul' => 'Batas PKWT 5 tahun',
                'pesan' => ucfirst(implode(', ', $bagian)).'. Pertimbangkan mengangkat jadi tetap.',
                'layar' => $layar, 'tingkat' => $lampau > 0 ? 'penting' : 'info'];
        }
        if ($dok !== []) {
            $n = count($dok);
            $sudah = count(array_filter($dok, fn (array $x) => $x['berlaku_sampai'] < $tgl));
            $out[] = ['kode' => 'dokumen_segera_habis', 'judul' => 'Dokumen karyawan segera habis',
                'pesan' => "{$n} dokumen habis berlaku dalam ".self::PENGINGAT_HARI.' hari'
                    .($sudah > 0 ? " ({$sudah} sudah lewat)" : '').'.',
                'layar' => '/kelola/karyawan?saring=dokumen', 'tingkat' => $sudah > 0 ? 'penting' : 'info'];
        }

        return $out;
    }

    private static function namaBulan(string $bulan): string
    {
        $nama = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $ts = strtotime($bulan.'-01');

        return $nama[(int) date('n', $ts)] ?? $bulan;
    }

    /** Suggest a correction after yesterday's scheduled shift has ended. */
    private function kemarinTanpaAbsen(string $uid, string $tgl, int $now): ?array
    {
        if ((int) $this->settings->get('koreksiMaksHari', 7) < 1) {
            return null;
        }
        $kemarin = date('Y-m-d', strtotime($tgl.' -1 day'));
        $shift = $this->hadir->shiftFor($uid, $kemarin);
        if (! is_array($shift) || ! empty($shift['libur']) || strtoupper($shift['kode']) === 'OFF') {
            return null;
        }
        $blok = $shift['blok'] ?? [];
        $akhir = $blok === [] ? $shift : $blok[array_key_last($blok)];
        $selesai = PunchRules::akhirJadwalMs($kemarin, $akhir['mulai'], $akhir['selesai']);
        if ($selesai === null || $now <= $selesai) {
            return null;
        }
        if (HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $kemarin)->exists()) {
            return null;
        }
        $karyawan = HrisKaryawan::query()->with('divisi')->where('user_id', $uid)->first();
        $gabung = $karyawan?->tanggal_gabung?->format('Y-m-d');
        $keluar = $karyawan?->tanggal_keluar?->format('Y-m-d');
        if (($gabung !== null && $kemarin < $gabung) || ($keluar !== null && $kemarin > $keluar)
            || (($shift['sumber'] === 'BAWAAN' || $karyawan?->divisi?->jenis === 'kantor')
                && HrisKalender::query()->where('tanggal', $kemarin)->exists())
            || $this->periode->terkunci($kemarin)) {
            return null;
        }
        if (HrisPengajuan::query()->where('user_id', $uid)->where('status', 'DISETUJUI')
            ->where('tgl_mulai', '<=', $kemarin)->where('tgl_selesai', '>=', $kemarin)->exists()
            || HrisKoreksiAbsen::query()->where('user_id', $uid)->where('tanggal_kerja', $kemarin)
                ->whereIn('status', [HrisKoreksiAbsen::MENUNGGU, HrisKoreksiAbsen::DISETUJUI])->exists()) {
            return null;
        }

        return ['kode' => 'kemarin_tanpa_absen', 'judul' => 'Kemarin tidak ada absen',
            'pesan' => 'Kalau kamu bekerja kemarin, ajukan koreksi jam masuk.',
            'layar' => '/pengajuan/koreksi?tanggal='.$kemarin.'&arah=MASUK&blok=1', 'tingkat' => 'info'];
    }

    /** 1. No MASUK X minutes after the shift starts (skips days off). */
    private function belumMasuk(string $uid, string $tgl, int $menit): ?array
    {
        try {
            $shift = $this->hadir->shiftFor($uid, $tgl, $menit);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($shift) || ! empty($shift['libur'])) {
            return null;
        }
        $batas = (int) $this->settings->get('perhatianTelatMenit', 15);
        $blok = is_array($shift['blok'] ?? null) ? $shift['blok'] : [];
        // J4: on a block shift the check belongs to the block the clock is
        // in, not to the whole-day span. The gap boundary is the same one
        // used when a MASUK is assigned to a block.
        if (count($blok) >= 2) {
            $nomor = PunchRules::blokUntuk($blok, $menit);
            $jam = $blok[$nomor - 1] ?? null;
            $mulai = PunchRules::jamKeMenit($jam['mulai'] ?? '');
            if ($mulai < 0 || $menit < $mulai + $batas) {
                return null;
            }
            $masuk = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', 'MASUK')
                ->where('blok', $nomor)
                ->where('status', '!=', 'DITOLAK')->exists();
            if ($masuk) {
                return null;
            }

            return ['kode' => 'belum_masuk', 'judul' => 'Belum absen masuk blok '.$nomor,
                'pesan' => 'Blok '.$nomor.' shift '.self::s($shift['kode'] ?? '').' mulai '
                    .self::s($jam['mulai'] ?? '').'. Absen masuk sekarang.',
                'layar' => '/absen', 'tingkat' => 'penting'];
        }
        $mulai = PunchRules::jamKeMenit($shift['mulai'] ?? '');
        if ($mulai < 0) {
            return null;
        }
        if ($menit < $mulai + $batas) {
            return null;
        }
        $masuk = HrisKetukan::query()->where('user_id', $uid)
            ->where('tanggal_kerja', $tgl)->where('arah', 'MASUK')
            ->where('status', '!=', 'DITOLAK')->exists();
        if ($masuk) {
            return null;
        }

        return ['kode' => 'belum_masuk', 'judul' => 'Belum absen masuk',
            'pesan' => 'Shift '.self::s($shift['kode'] ?? '').' mulai '.self::s($shift['mulai'] ?? '').'. Absen masuk sekarang.',
            'layar' => '/absen', 'tingkat' => 'penting'];
    }

    /** 2. MASUK without PULANG X minutes after the shift (or block) ends. */
    private function belumPulang(string $uid, string $tgl, int $menit): ?array
    {
        // No MASUK at all means there is nothing to close, plain or block.
        $masuk = HrisKetukan::query()->where('user_id', $uid)
            ->where('tanggal_kerja', $tgl)->where('arah', 'MASUK')
            ->where('status', '!=', 'DITOLAK')->orderByDesc('waktu')->first();
        if ($masuk === null) {
            return null;
        }
        try {
            $shift = $this->hadir->shiftFor($uid, $tgl);
        } catch (Throwable) {
            return null;
        }
        if (! is_array($shift) || ! empty($shift['libur'])) {
            return null;
        }
        $batas = (int) $this->settings->get('perhatianPulangMenit', 60);
        $blok = is_array($shift['blok'] ?? null) ? $shift['blok'] : [];
        // J4: every block keeps its own pair, so a missed PULANG of block 1
        // still warns after block 2 has started.
        if (count($blok) >= 2) {
            $rows = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('status', '!=', 'DITOLAK')
                ->get(['blok', 'arah']);
            $peta = [];
            foreach ($rows as $r) {
                $peta[max(1, (int) $r->blok)][(string) $r->arah] = true;
            }
            foreach ($blok as $i => $b) {
                $nomor = $i + 1;
                if (empty($peta[$nomor]['MASUK']) || ! empty($peta[$nomor]['PULANG'])) {
                    continue;
                }
                $mulai = PunchRules::jamKeMenit($b['mulai'] ?? '');
                $selesai = PunchRules::jamKeMenit($b['selesai'] ?? '');
                // A block that crosses midnight belongs to the next day's log,
                // like the existing lintas_hari guard below.
                if ($mulai < 0 || $selesai < 0 || $selesai <= $mulai || $menit < $selesai + $batas) {
                    continue;
                }

                return ['kode' => 'belum_pulang', 'judul' => 'Belum absen pulang blok '.$nomor,
                    'pesan' => 'Blok '.$nomor.' shift '.self::s($shift['kode'] ?? '').' selesai '
                        .self::s($b['selesai'] ?? '').'. Absen pulang sekarang.',
                    'layar' => '/absen', 'tingkat' => 'penting'];
            }

            return null;
        }
        $pulang = HrisKetukan::query()->where('user_id', $uid)
            ->where('tanggal_kerja', $tgl)->where('arah', 'PULANG')
            ->where('status', '!=', 'DITOLAK')->exists();
        if ($pulang) {
            return null;
        }
        if (! empty($shift['lintas_hari'])) {
            return null;
        }
        // Flexible hours: the day ends when the work counted from the MASUK is done.
        $fleksibel = HrisAttendanceService::fleksibelDari($masuk);
        $selesai = $fleksibel === null ? PunchRules::jamKeMenit($shift['selesai'] ?? '')
            : PunchRules::menitWib((int) $masuk->waktu) + $fleksibel;
        if ($selesai < 0) {
            return null;
        }
        if ($menit < $selesai + $batas) {
            return null;
        }
        if ($fleksibel !== null) {
            return ['kode' => 'belum_pulang', 'judul' => 'Belum absen pulang',
                'pesan' => 'Jam kerjamu selesai '.PunchRules::jamWib((int) $masuk->waktu + $fleksibel * 60000).'. Absen pulang sekarang.',
                'layar' => '/absen', 'tingkat' => 'penting'];
        }

        return ['kode' => 'belum_pulang', 'judul' => 'Belum absen pulang',
            'pesan' => 'Shift selesai '.self::s($shift['selesai'] ?? '').'. Absen pulang sekarang.',
            'layar' => '/absen', 'tingkat' => 'penting'];
    }

    /** 3. Own PH batches expiring within 14 days with a remaining balance. */
    private function phSegeraHangus(string $uid, string $today): ?array
    {
        $batas = date('Y-m-d', strtotime($today.' +14 days'));
        $n = 0;
        $dekat = null;
        foreach (HrisSaldoMutasi::query()->where('user_id', $uid)->where('jenis', 'PH')
            ->whereColumn('batch_id', 'id')->whereNotNull('kedaluwarsa')
            ->whereBetween('kedaluwarsa', [$today, $batas])->orderBy('kedaluwarsa')->get() as $e) {
            if ($this->saldo->sisaBatch($e->id) <= 0) {
                continue;
            }
            $n++;
            $dekat ??= $e->kedaluwarsa->format('Y-m-d');
        }
        if ($n === 0) {
            return null;
        }

        return ['kode' => 'ph_hangus', 'judul' => 'PH segera hangus',
            'pesan' => $n === 1
                ? "1 PH hangus {$dekat}. Ajukan sebelum hangus."
                : "{$n} PH hangus sebelum {$dekat}. Ajukan sebelum hangus.",
            'layar' => '/pengajuan', 'tingkat' => 'info'];
    }

    /**
     * 4b. Payroll draft under parallel approval (HR + Finance + Owner each
     * approve; the third locks the run). Only the newest run matters, and a
     * locked one raises nothing.
     *
     * A returned draft (catatan_finance set by kembalikan(), which also voids
     * every approval) waits on HR alone: only HR is told, nobody else.
     * Otherwise each caller is nudged for the peran they hold and can still
     * approve (same rule as HrisPayrollRunService::peranSaya), with the count
     * of approvals already in.
     */
    private function pemeriksaanPayroll(array $me): ?array
    {
        $run = HrisPayrollRun::query()->orderByDesc('bulan')->first();
        if (! $run || strtoupper((string) $run->status) === 'TERKUNCI') {
            return null;
        }
        $bulan = (string) $run->bulan;
        $nama = self::namaBulan($bulan);
        $layar = '/kelola/payroll/run?bulan='.$bulan;
        $catatan = self::s($run->catatan_finance ?? '');
        if ($catatan !== '') {
            if (! $this->lingkup->isHr($me)) {
                return null;
            }

            return ['kode' => 'draf_gaji_dikembalikan', 'judul' => 'Draf gaji '.$nama.' dikembalikan',
                'pesan' => 'Catatan: '.$catatan, 'layar' => $layar, 'tingkat' => 'penting'];
        }
        $peran = $this->payroll->peranSaya($run, $me);
        if ($peran === []) {
            return null;
        }
        $label = ['hr' => 'HR', 'finance' => 'Finance', 'owner' => 'Owner'];
        $pesan = 'Setujui sebagai '.implode(' dan ', array_map(fn (string $p) => $label[$p], $peran));
        if (array_intersect($peran, ['finance', 'owner']) !== []) {
            $pesan .= ', atau kembalikan ke HR';
        }
        $pesan .= '. Sudah '.HrisPayrollRunService::jumlahSetuju($run).' dari 3 persetujuan.';

        return ['kode' => 'draf_gaji_menunggu', 'judul' => 'Draf gaji '.$nama.' menunggu persetujuan Anda',
            'pesan' => $pesan, 'layar' => $layar, 'tingkat' => 'penting'];
    }

    /** 4. Requests waiting for your approval (approvers only: heads, wakil (F12) and HR). */
    private function pengajuanMenunggu(array $me): ?array
    {
        $isHr = $this->lingkup->isHr($me);
        $divisi = $this->lingkup->divisiPutus($me);
        if (! $isHr && $divisi === []) {
            return null;
        }
        if ($isHr) {
            $n = HrisPengajuan::query()
                ->whereIn('status', ['MENUNGGU', 'MENUNGGU_HRD'])->count();
        } else {
            $n = 0;
            foreach (HrisPengajuan::query()->where('status', 'MENUNGGU')->get() as $r) {
                try {
                    $d = $this->jadwal->divisiUser($r->user_id);
                } catch (Throwable) {
                    continue;
                }
                if ($r->user_id !== self::s($me['id'] ?? '') && in_array($d, $divisi, true)
                    && $this->lingkup->bolehPutusDivisi($me, $d, $r->user_id)) {
                    $n++;
                }
            }
        }
        if ($n === 0) {
            return null;
        }

        return ['kode' => 'pengajuan_menunggu', 'judul' => 'Pengajuan menunggu keputusan',
            'pesan' => $n === 1
                ? '1 pengajuan menunggu keputusan Anda.'
                : "{$n} pengajuan menunggu keputusan Anda.",
            'layar' => $isHr || $this->lingkup->isHead($me) ? '/kelola/pengajuan' : '/persetujuan', 'tingkat' => 'penting'];
    }

    /** 5. Your own request or queue decisions from the last 3 days. */
    private function putusanTerbaru(string $uid, int $now): ?array
    {
        $ambang = $now - 3 * 24 * 3600 * 1000;
        $ketukan = HrisKetukan::query()->where('user_id', $uid)
            ->whereIn('status', ['VALID', 'DITOLAK'])
            ->where('diputus_at', '>=', $ambang)->count();
        $pengajuan = HrisPengajuan::query()->where('user_id', $uid)
            ->whereIn('status', ['DISETUJUI', 'DITOLAK'])
            ->where(function ($q) use ($ambang): void {
                $q->where('head_at', '>=', $ambang)->orWhere('hrd_at', '>=', $ambang);
            })->count();
        $n = $ketukan + $pengajuan;
        if ($n === 0) {
            return null;
        }

        return ['kode' => 'putusan_terbaru', 'judul' => 'Ada keputusan baru',
            'pesan' => $n === 1
                ? '1 pengajuan atau absen Anda sudah diputus. Lihat hasilnya.'
                : "{$n} pengajuan atau absen Anda sudah diputus. Lihat hasilnya.",
            'layar' => '/riwayat', 'tingkat' => 'info'];
    }

    /**
     * Warning for HR when PROBATION employees have alpa days in the current month.
     * Evaluates in batch: 1 query for PROBATION employees, then 1 month recap if any exist.
     * No per-person queries.
     *
     * @return array<int,array{kode:string,judul:string,pesan:string,layar:string,tingkat:string}>
     */
    private function alpaTraining(string $tgl): array
    {
        $bulan = substr($tgl, 0, 7);

        // Reminder only, not money, so a recap failure must not crash the main dashboard.
        try {
            $hasil = Cache::remember("hris:alpa-training:{$bulan}", 600, function () use ($bulan): array {
                $probation = HrisKaryawan::query()
                    ->whereRaw('UPPER(status_kerja) = ?', ['PROBATION'])
                    ->get(['user_id', 'status_kerja']);

                if ($probation->isEmpty()) {
                    return [];
                }

                $rekap = $this->rekap->rekap($bulan);
                $probationMap = $probation->keyBy(fn (HrisKaryawan $k) => (string) $k->user_id);

                $baris = is_array($rekap['baris'] ?? null) ? $rekap['baris'] : [];
                $out = [];
                foreach ($baris as $b) {
                    $uid = (string) ($b['user_id'] ?? '');
                    if (! isset($probationMap[$uid])) {
                        continue;
                    }
                    $alpa = (int) ($b['total']['alfa'] ?? 0);
                    if ($alpa <= 0) {
                        continue;
                    }
                    $nama = (string) (($b['nama'] ?? '') !== '' ? $b['nama'] : $uid);
                    $out[] = [
                        'kode' => 'alpa_training',
                        'judul' => 'Alpa saat training',
                        'pesan' => "{$nama} memiliki {$alpa} hari alpa di bulan ini. SOP training menganggapnya gagal, keputusan tetap di HR.",
                        'layar' => '/kelola/rekap-absensi?bulan='.$bulan,
                        'tingkat' => 'penting',
                    ];
                }

                return $out;
            });

            return is_array($hasil) ? $hasil : [];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Warning for HR when employees have incomplete dates for monthly leave accrual.
     * Only active when cutiBulananAktif is on.
     */
    private function cutiDataKurang(string $tgl): ?array
    {
        if (! (bool) $this->settings->get('cutiBulananAktif', false)) {
            return null;
        }

        $n = HrisKaryawan::query()
            ->where(function ($q) use ($tgl) {
                $q->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', $tgl);
            })
            ->where(function ($q) use ($tgl) {
                $q->where(function ($sub) use ($tgl) {
                    $sub->whereRaw('UPPER(status_kerja) = ?', ['PROBATION'])
                        ->where(function ($dateQ) use ($tgl) {
                            $dateQ->whereNull('akhir_percobaan')
                                ->orWhere('akhir_percobaan', '<', $tgl);
                        });
                })->orWhere(function ($sub) {
                    $sub->whereRaw('UPPER(status_kerja) IN (?, ?)', ['KONTRAK', 'TETAP'])
                        ->whereNull('akhir_percobaan')
                        ->whereNull('tanggal_gabung');
                });
            })
            ->count();

        if ($n === 0) {
            return null;
        }

        return [
            'kode' => 'cuti_data_kurang',
            'judul' => 'Data cuti karyawan belum lengkap',
            'pesan' => $n === 1
                ? '1 karyawan memiliki data tanggal belum lengkap untuk jatah cuti bulanan.'
                : "{$n} karyawan memiliki data tanggal belum lengkap untuk jatah cuti bulanan.",
            'layar' => '/kelola/karyawan',
            'tingkat' => 'penting',
        ];
    }
}
