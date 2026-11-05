<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPayrollRapel;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisTarifUangMakan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Jadwal\Services\JadwalService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Seven fake employees for October 2026, one pay rule each. Shared by the Pest
 * full-cycle test and tools/seed-siklus-gaji.php. Attendance rows are planted,
 * so the camera and GPS path is not part of this.
 *
 * October 2026 has 27 Monday-to-Saturday days, so a base of Rp2.700.000 is
 * Rp100.000 a day. Hand-worked expected figures: siklus-gaji-harapan below.
 */
final class SkenarioSiklusGaji
{
    public const BULAN = '2026-10';

    public const SEKARANG = '2026-11-05 10:00:00';

    public const PIN = '1234';

    public const UANG_MAKAN = 25000;

    /**
     * Expected take-home per person, worked by hand, before rounding to hundreds
     * (all of these are already round).
     */
    public const HARAPAN = [
        'Andi Uji' => ['pokok' => 2700000, 'tunjangan_jabatan' => 300000, 'transport_makan' => 945000, 'thp' => 3945000],
        'Bela Uji' => ['pokok' => 2600000, 'transport_makan' => 650000, 'denda_telat' => 20000, 'denda_alpa' => 50000, 'thp' => 3180000],
        'Cici Uji' => ['pokok' => 2600000, 'transport_makan' => 575000, 'thp' => 3175000],
        'Dedi Uji' => ['pokok' => 1341935, 'transport_makan' => 350000, 'thp' => 1691900],
        'Eka Uji' => ['pokok' => 1258065, 'transport_makan' => 325000, 'total_tambahan' => 300000, 'thp' => 1883100],
        'Fani Uji' => ['pokok' => 3240000, 'transport_makan' => 675000, 'total_tambahan' => 500000, 'total_potongan_lain' => 100000, 'thp' => 4315000],
        'Gita Uji' => ['pokok' => 2700000, 'transport_makan' => 675000, 'lembur' => 30000, 'klaim' => 150000, 'rapel' => 50000, 'thp' => 3605000],
    ];

    /** @return array{hr:string, finance:string, orang:array<string,string>} display name → user id */
    public static function pasang(): array
    {
        $hr = self::akun('HR Uji');
        app(AccountService::class)->setModuleAccessCore('test', $hr, 'hris', true);
        app(AccountRepository::class)->grantAdmin($hr, 'hris');
        app(AccountRepository::class)->grantAdmin($hr, '*');
        app(OfficeAccess::class)->forgetUser($hr);

        // Finance examines the draft: module access, no HR admin, no payroll
        // write. The list in settings is the only thing that makes them
        // Finance (K4).
        $finance = self::akun('Finance Uji');
        app(AccountService::class)->setModuleAccessCore('test', $finance, 'hris', true);
        app(HrisSettingsService::class)->save(['finance' => [$finance]]);

        $struktur = app(HrisPayrollStrukturService::class);
        $struktur->simpanPengaturan(['tarifLemburJam' => 10000, 'hariKerjaSebulan' => 26, 'pembulatan' => 'ratusan',
            'bankUtama' => 'BCA', 'daftarBank' => ['BCA', 'BRI'],
            'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 10000, 'alpaPerHari' => 50000]], 'test');
        HrisTarifUangMakan::query()->create(['divisi' => '*', 'grade' => '', 'berlaku_dari' => '2026-01-01', 'nominal' => self::UANG_MAKAN]);

        $divisi = HrisDivisi::query()->create(['kode' => 'uji-bar', 'nama' => 'Bar Uji', 'jenis' => 'shift', 'urutan' => 90, 'aktif' => true]);
        $hari = self::hariKerjaBulan();
        $orang = [];
        $buat = function (string $nama, string $status, int $pokok, ?string $gabung = '2025-01-01', array $tunjangan = []) use (&$orang, $divisi, $struktur): string {
            $uid = self::akun($nama);
            HrisKaryawan::query()->create(['user_id' => $uid, 'divisi_id' => $divisi->id, 'status_kerja' => $status, 'tanggal_gabung' => $gabung]);
            $struktur->simpanStruktur($uid, ['pokok' => $pokok, 'tunjangan' => $tunjangan, 'bank_nama' => 'BCA', 'bank_no' => '100'.count($orang)], 'test');
            $orang[$nama] = $uid;

            return $uid;
        };

        // Andi: the plain month.
        $andi = $buat('Andi Uji', 'TETAP', 2700000, '2025-01-01', [
            ['nama' => 'Jabatan', 'nominal' => 300000], ['nama' => 'Transport', 'nominal' => 270000]]);
        self::bulanPenuh($andi, $hari);

        // Bela: probation, late twice, absent once.
        $bela = $buat('Bela Uji', 'PROBATION', 2700000);
        self::bulanPenuh($bela, $hari, kecuali: ['2026-10-15'], telat: ['2026-10-05', '2026-10-06']);

        // Cici: two leave days, one paid izin, one unpaid izin.
        $cici = $buat('Cici Uji', 'TETAP', 2700000);
        self::bulanPenuh($cici, $hari, kecuali: ['2026-10-07', '2026-10-08', '2026-10-09', '2026-10-10']);
        self::pengajuan($cici, 'CUTI', '2026-10-07', '2026-10-08');
        self::izin($cici, '2026-10-09', 'Sakit', true);
        self::izin($cici, '2026-10-10', 'Keperluan keluarga', false);

        // Dedi: joins on the 16th, 14 days of a 26-day standard month.
        $dedi = $buat('Dedi Uji', 'KONTRAK', 2600000, '2026-10-16');
        self::bulanPenuh($dedi, array_values(array_filter($hari, fn ($d) => $d >= '2026-10-16')));

        // Eka: last day the 15th, 13 days worked, 3 leave days unused.
        $eka = $buat('Eka Uji', 'TETAP', 2600000);
        self::bulanPenuh($eka, array_values(array_filter($hari, fn ($d) => $d <= '2026-10-15')));
        HrisKaryawan::query()->where('user_id', $eka)->update(['tanggal_keluar' => '2026-10-15', 'alasan_keluar' => 'RESIGN']);
        app(HrisBalanceService::class)->adjust('test', $eka, 'CUTI', 3, 'Saldo uji');

        // Fani: raised from October; a bonus and a deduction are entered by HR on the draft.
        $fani = $buat('Fani Uji', 'TETAP', 2700000);
        $struktur->jadwalkanPerubahan($fani, ['berlaku_bulan' => self::BULAN, 'pokok' => 3240000, 'alasan' => 'Kenaikan'], 'test');
        self::bulanPenuh($fani, $hari);

        // Gita: approved overtime and claim, plus a correction from September.
        $gita = $buat('Gita Uji', 'TETAP', 2700000);
        self::bulanPenuh($gita, $hari);
        HrisLembur::query()->create(['user_id' => $gita, 'tanggal' => '2026-10-20', 'mulai' => '18:00', 'selesai' => '21:00', 'jam' => 3,
            'alasan' => 'Event', 'pra_setuju' => true, 'status' => 'DISETUJUI']);
        HrisKlaim::query()->create(['user_id' => $gita, 'kategori' => 'BBM', 'nominal' => 150000, 'struk_nama' => 'struk.png',
            'tanggal' => '2026-10-21', 'status' => 'DISETUJUI']);
        HrisPayrollRapel::query()->create(['bulan' => self::BULAN, 'user_id' => $gita, 'selisih' => 50000, 'alasan' => 'Kurang bayar September']);

        return ['hr' => $hr, 'finance' => $finance, 'orang' => $orang];
    }

    /** What HR types on the draft: Fani's bonus and deduction. */
    public static function barisHr(array $orang): array
    {
        return [['user_id' => $orang['Fani Uji'],
            'tambahan' => [['nama' => 'Bonus event', 'nominal' => 500000]],
            'potongan_lain' => [['nama' => 'Ganti seragam', 'nominal' => 100000]]]];
    }

    /** @return array<int,string> Monday-to-Saturday dates of the month */
    public static function hariKerjaBulan(): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse(self::BULAN.'-01'); $d->format('Y-m') === self::BULAN; $d = $d->addDay()) {
            if (! $d->isSunday()) {
                $out[] = $d->format('Y-m-d');
            }
        }

        return $out;
    }

    /** Rosters every date and punches in and out, except the listed dates. */
    public static function bulanPenuh(string $uid, array $hari, array $kecuali = [], array $telat = []): void
    {
        foreach ($hari as $d) {
            app(JadwalService::class)->saveCells([['u' => $uid, 'd' => $d, 't' => 'PAGI', 'm' => '08:00', 's' => '17:00']], [], 'test',
                ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);
            if (! in_array($d, $kecuali, true)) {
                self::ketuk($uid, $d, in_array($d, $telat, true) ? 30 : 0);
            }
        }
    }

    public static function ketuk(string $uid, string $tanggal, int $telatMenit = 0): void
    {
        $ms = fn (int $jam, int $menit) => CarbonImmutable::parse($tanggal, 'Asia/Jakarta')->setTime($jam, $menit)->getTimestamp() * 1000;
        $dasar = ['user_id' => $uid, 'tanggal_kerja' => $tanggal, 'blok' => 1, 'status' => 'VALID', 'shift_kode' => 'PAGI',
            'shift_mulai' => '08:00', 'shift_selesai' => '17:00', 'shift_sumber' => 'JADWAL', 'dalam_area' => true, 'wajah_ok' => true];
        HrisKetukan::query()->create($dasar + ['arah' => 'MASUK', 'waktu' => $ms(8, $telatMenit),
            'info' => $telatMenit > 0 ? ['telat_menit' => $telatMenit] : null]);
        HrisKetukan::query()->create($dasar + ['arah' => 'PULANG', 'waktu' => $ms(17, 0)]);
    }

    public static function pengajuan(string $uid, string $jenis, string $dari, string $sampai, array $lain = []): void
    {
        HrisPengajuan::query()->create(['user_id' => $uid, 'jenis' => $jenis, 'tgl_mulai' => $dari, 'tgl_selesai' => $sampai,
            'hari' => (int) CarbonImmutable::parse($dari)->diffInDays($sampai) + 1, 'alasan' => 'Uji',
            'status' => HrisPengajuan::DISETUJUI] + $lain);
    }

    private static function izin(string $uid, string $tanggal, string $nama, bool $dibayar): void
    {
        $jenis = HrisIzinJenis::query()->firstOrCreate(['nama' => $nama], ['id' => (string) Str::ulid(), 'dibayar' => $dibayar, 'wajib_bukti' => false, 'aktif' => true]);
        self::pengajuan($uid, 'IZIN', $tanggal, $tanggal, ['izin_jenis_id' => $jenis->id, 'izin_jenis_nama' => $nama, 'izin_dibayar' => $dibayar]);
    }

    private static function akun(string $nama): string
    {
        return (string) app(AccountService::class)->saveUserCore(['name' => $nama, 'pin' => self::PIN])['id'];
    }
}
