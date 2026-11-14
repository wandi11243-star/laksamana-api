<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisWajah;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisKpiService;
use App\Modules\Hris\Services\HrisScoreService;
use App\Modules\Hris\Services\PunchRules;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * Volume pins (021): agregat terberat dijepit dengan data buatan dalam
 * jumlah besar + batas query (bukan wall-clock). Pola query log mengikuti
 * MenuPublicTest: flush + enable, panggil, hitung.
 */

beforeEach(fn () => Storage::fake('local'));

/** Nol-kan lalu nyalakan query log di semua koneksi. */
function volResetLog(): void
{
    foreach (array_keys(config('database.connections')) as $nama) {
        try {
            DB::connection($nama)->flushQueryLog();
            DB::connection($nama)->enableQueryLog();
        } catch (Throwable) {
        }
    }
}

/** Jumlah query yang tercatat di semua koneksi sejak volResetLog. */
function volHitungQuery(): int
{
    $n = 0;
    foreach (array_keys(config('database.connections')) as $nama) {
        try {
            $n += count(DB::connection($nama)->getQueryLog());
        } catch (Throwable) {
        }
    }

    return $n;
}

/** Satu baris wajah AKTIF langsung (isi descriptor tidak penting di sini). */
function volWajah(string $uid, int $i): void
{
    $d = array_fill(0, 128, 0.5);
    for ($j = 0; $j < 8; $j++) {
        $d[($i * 8 + $j) % 128] = -0.5;
    }
    HrisWajah::query()->create([
        'user_id' => $uid, 'model' => 'sface-2021dec-int8',
        'descriptor' => $d, 'status' => 'AKTIF',
    ]);
}

/** Satu baris audit wajah_dicek langsung. */
function volCek(string $uid, ?float $skor, bool $cocok, int $waktu, string $model = 'sface-2021dec-int8'): void
{
    HrisAudit::query()->create([
        'waktu' => $waktu, 'aktor' => 'uji', 'aksi' => 'wajah_dicek',
        'ref_tipe' => 'hris_wajah', 'ref_id' => $uid,
        'data' => ['skor' => $skor, 'cocok' => $cocok, 'model' => $model],
    ]);
}

/** Hadir pagi yang VALID: daftar wajah + shift + ketuk MASUK 07:55. */
function volHadir(string $uid, int $day): void
{
    hrisEnrolOnce($uid);
    hrisPlantShift($uid, hrisDate(2026, 9, $day), 'PAGI', '08:00', '17:00');
    app(HrisAttendanceService::class)->recordPunch(['id' => $uid, 'name' => $uid],
        hrisWajahPunch($uid, 'MASUK', []), hrisMs(2026, 9, $day, 7, 55));
    hrisTutup($uid, hrisMs(2026, 9, $day, 7, 55), 545);
}

it('mendaftar wajah dengan query tetap pada bulk audit', function () {
    hrisSettings();
    $sekarang = PunchRules::ms();
    $hari = 24 * 3600 * 1000;

    foreach (range(0, 7) as $i) {
        volWajah(sprintf('u-vol-%02d', $i), $i);
    }
    // Lima pengguna × 12 gagal dalam 7 hari + 8 lolos.
    foreach (range(0, 4) as $i) {
        $uid = sprintf('u-vol-%02d', $i);
        foreach (range(0, 11) as $k) {
            volCek($uid, 1.0, false, $sekarang - $hari - $k * 3600 * 1000);
        }
        foreach (range(0, 7) as $k) {
            volCek($uid, 0.0, true, $sekarang - $hari - $k * 3600 * 1000);
        }
    }
    // Baris tua (> 7 hari), tanpa kunci cocok, dan aksi lain diabaikan.
    volCek('u-vol-00', 1.0, false, $sekarang - 8 * $hari);
    HrisAudit::query()->create(['waktu' => $sekarang - $hari, 'aktor' => 'uji',
        'aksi' => 'wajah_dicek', 'ref_tipe' => 'hris_wajah', 'ref_id' => 'u-vol-00',
        'data' => ['skor' => 1.0, 'model' => 'sface-2021dec-int8']]);
    HrisAudit::query()->create(['waktu' => $sekarang - $hari, 'aktor' => 'uji',
        'aksi' => 'wajah_didaftarkan', 'ref_tipe' => 'hris_wajah', 'ref_id' => 'u-vol-00',
        'data' => ['model' => 'sface-2021dec-int8']]);

    // Instans baru tiap panggilan: hangatkanNama di-cache per instans,
    // jadi pemakaian ulang menyembunyikan query nama dari hitungan.
    $wajah = fn (): array => app(HrisAttendanceService::class)->listFaces();
    $daftar = $wajah();
    expect($daftar)->toHaveCount(8);
    foreach (range(0, 4) as $i) {
        $baris = collect($daftar)->firstWhere('user_id', sprintf('u-vol-%02d', $i));
        expect($baris)->toMatchArray(['gagal_cek_7h' => 12, 'jumlah_descriptor' => 1]);
    }
    expect(collect($daftar)->firstWhere('user_id', 'u-vol-07'))
        ->toMatchArray(['gagal_cek_7h' => 0, 'nama' => 'u-vol-07']);

    volResetLog();
    $wajah();
    $kecil = volHitungQuery();

    // Audit 3× lipat + wajah 2× lipat: query harus tetap sama.
    foreach (range(8, 15) as $i) {
        volWajah(sprintf('u-vol-%02d', $i), $i);
    }
    foreach (range(0, 7) as $i) {
        $uid = sprintf('u-vol-%02d', $i);
        foreach (range(0, 29) as $k) {
            volCek($uid, 1.0, false, $sekarang - 2 * $hari - $k * 3600 * 1000);
        }
    }

    volResetLog();
    $besar = $wajah();
    $besarN = volHitungQuery();

    expect($besarN)->toBe($kecil)->and($kecil)->toBeLessThanOrEqual(4);
    expect($besar)->toHaveCount(16);
    expect(collect($besar)->firstWhere('user_id', 'u-vol-02'))->toMatchArray(['gagal_cek_7h' => 42]);
    expect(collect($besar)->firstWhere('user_id', 'u-vol-06'))->toMatchArray(['gagal_cek_7h' => 30]);
    expect(collect($besar)->firstWhere('user_id', 'u-vol-09'))->toMatchArray(['gagal_cek_7h' => 0]);
});

it('mengalibrasi distribusi skor miring dengan query tetap', function () {
    hrisSettings();
    $sekarang = PunchRules::ms();
    $hari = 24 * 3600 * 1000;
    $model = 'sface-2021dec-int8';

    // Miring 9:1 — 90 lolos (skor 0,0) lawan 10 gagal (skor 1,0).
    foreach (range(1, 90) as $k) {
        volCek('u-dwipa', 0.0, true, $sekarang - $hari);
    }
    foreach (range(1, 10) as $k) {
        volCek('u-dwipa', 1.0, false, $sekarang - $hari);
    }
    // Kelompok model lain, baris tua, skor null, dan tanpa model.
    foreach (range(1, 3) as $k) {
        volCek('u-dwipa', 0.2, true, $sekarang - $hari, 'model-lain');
    }
    volCek('u-dwipa', 1.0, false, $sekarang - 91 * $hari);
    volCek('u-dwipa', null, false, $sekarang - $hari);
    HrisAudit::query()->create(['waktu' => $sekarang - $hari, 'aktor' => 'uji',
        'aksi' => 'wajah_dicek', 'ref_tipe' => 'hris_wajah', 'ref_id' => 'u-dwipa',
        'data' => ['skor' => 0.5, 'cocok' => true]]);

    $svc = app(HrisAttendanceService::class);
    $kal = $svc->kalibrasi();
    expect($kal[$model])->toMatchArray(['n' => 100, 'p50' => 0.0, 'p90' => 0.0, 'p95' => 1.0, 'p99' => 1.0]);
    expect($kal['model-lain'])->toMatchArray(['n' => 3, 'p50' => 0.2, 'p90' => 0.2, 'p95' => 0.2, 'p99' => 0.2]);

    volResetLog();
    // First measured call must also recompute (line 171 warmed the WIB
    // day-cache): forget so the pin compares uncached-vs-uncached.
    Cache::forget('hris:kalibrasi:v1:'.PunchRules::tglWib(PunchRules::ms()));
    $svc->kalibrasi();
    $kecil = volHitungQuery();

    // 5× lipat dengan kemiringan yang sama.
    foreach (range(1, 360) as $k) {
        volCek('u-dwipa', 0.0, true, $sekarang - 2 * $hari);
    }
    foreach (range(1, 40) as $k) {
        volCek('u-dwipa', 1.0, false, $sekarang - 2 * $hari);
    }

    volResetLog();
    // kalibrasi() caches per WIB day (intended production behavior): forget
    // the first-phase result so the second call recomputes over both phases.
    Cache::forget('hris:kalibrasi:v1:'.PunchRules::tglWib(PunchRules::ms()));
    $kal2 = $svc->kalibrasi();
    $besar = volHitungQuery();

    expect($besar)->toBe($kecil)->and($kecil)->toBeLessThanOrEqual(2);
    expect($kal2[$model])->toMatchArray(['n' => 500, 'p50' => 0.0, 'p90' => 0.0, 'p95' => 1.0, 'p99' => 1.0]);
});

it('menghitung skor enam komponen dengan matematika terbobot', function () {
    hrisSettings(['tanpaShiftBoleh' => false, 'kpiInputAktif' => true]);
    hrisMakeHr('u-admin');
    $div = app(JadwalService::class)->divisiUser('u-dwipa');
    expect($div)->not->toBe('');

    $kpi = app(HrisKpiService::class);
    $kpi->saveTemplate(['divisi' => $div, 'berlaku_dari' => '2026-01-01',
        'item' => [
            ['nama' => 'Omzet', 'target' => 100, 'arah' => 'NAIK', 'bobot' => 1],
            ['nama' => 'Komplain', 'target' => 10, 'arah' => 'TURUN', 'bobot' => 1],
        ]], 'test');
    foreach ($kpi->nilai($div, '2026-09')['item'] as $it) {
        $kpi->saveRealisasi(['item_id' => $it['id'], 'bulan' => '2026-09',
            'nilai' => $it['nama'] === 'Omzet' ? 80 : 20], 'test');
    }
    app(HrisScoreService::class)->nilaiBawahan(['id' => 'u-admin', 'name' => 'Admin'],
        'u-dwipa', '2026-09', ['kerjasama' => 4, 'inisiatif' => 5]);

    hrisClearMonth('u-dwipa', '2026-09');
    foreach ([7, 8, 9, 10] as $d) {
        volHadir('u-dwipa', $d);
    }

    $svc = app(HrisScoreService::class);
    $bobot = ['kehadiran' => 25, 'ketepatan' => 15, 'kpi_tim' => 20,
        'pelatihan' => 10, 'disiplin' => 15, 'penilaian' => 15];
    $svc->saveFormula($bobot, '2026-09-01', 'test');
    $hitung = fn (): array => app(HrisScoreService::class)->hitung('u-dwipa', '2026-09');
    $hitung(); // pemanasan: baris dibuat, cache/setting stabil

    volResetLog();
    $r = $hitung();
    $kecil = volHitungQuery();

    $komp = $r['komponen'];
    expect(array_keys($komp))->toEqualCanonicalizing(array_keys($bobot));
    // Omzet 80 + Komplain TURUN 10/20 → (80 + 50) / 2 = 65; nilai 4,5 → 90.
    expect($komp['kehadiran']['skor'])->toEqual(100.0)
        ->and($komp['ketepatan']['skor'])->toEqual(100.0)
        ->and($komp['disiplin']['skor'])->toEqual(100.0)
        ->and($komp['kpi_tim']['skor'])->toEqual(65.0)
        ->and($komp['penilaian']['skor'])->toEqual(90.0);
    // Matematika terbobot dihitung ulang dari keluarannya (pelatihan ikut apa adanya).
    $total = array_sum($bobot);
    $skor = 0.0;
    $kel = 0.0;
    foreach ($bobot as $k => $b) {
        $skor += $b * (float) $komp[$k]['skor'];
        $kel += $b * (float) $komp[$k]['kelengkapan'];
    }
    expect($r['skor'])->toEqual(round($skor / $total, 2))
        ->and($r['kelengkapan'])->toEqual(round($kel / $total, 2))
        ->and($r['formula_versi'])->toBe(1)
        ->and($r['diranking'])->toBeTrue();

    // Ketukan 2,5× lipat. Panggilan pertama setelah tumbuh menyerap UPDATE
    // (data berubah → Eloquent menulis); yang dijepit adalah tunak-vs-tunak.
    foreach ([11, 12, 14, 15, 16, 17] as $d) {
        volHadir('u-dwipa', $d);
    }
    $hitung();
    volResetLog();
    $r2 = $hitung();
    $besar = volHitungQuery();

    expect($besar)->toBe($kecil)->and($kecil)->toBeLessThanOrEqual(22);
    expect($r2['komponen']['kehadiran'])->toMatchArray(['skor' => 100.0]);
    expect($r2['komponen']['ketepatan']['skor'])->toEqual(100.0);
});
