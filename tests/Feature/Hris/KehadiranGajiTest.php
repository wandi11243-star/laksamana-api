<?php

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisPeriodeKunci;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisRequestService;
use Illuminate\Support\Carbon;

require_once __DIR__.'/helpers.php';

/*
 * P5: izin kinds set by HR, and payroll reading attendance and the meal
 * allowance from the monthly recap. One Sanctum identity per test.
 */

function gajiSiap(): string
{
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    hrisMakeHr('u-admin');
    app(AccountRepository::class)->grantAdmin('u-admin', '*');
    app(HrisPayrollStrukturService::class)->simpanPengaturan([
        'pembulatan' => 'satuan',
        'terPerTahun' => [['tahun' => 2026, 'baris' => [['kategori' => 'A', 'penghasilanSampai' => 99000000, 'tarifPersen' => 0]]]],
        'bpjsPerTahun' => [['tahun' => 2026, 'kesehatanPersenKaryawan' => 0, 'kesehatanPersenPerusahaan' => 0, 'batasUpahKesehatan' => 0,
            'jhtPersenKaryawan' => 0, 'jhtPersenPerusahaan' => 0, 'jpPersenKaryawan' => 0, 'jpPersenPerusahaan' => 0, 'batasUpahJp' => 0,
            'jkkPersenPerusahaan' => 0, 'jkmPersenPerusahaan' => 0]],
    ], 'test');
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 3000000], 'test');
    hrisClearMonth($crew, '2026-09');

    return $crew;
}

/** Only this crew member stays employed, so no one else blocks the lock. */
function gajiHanyaKru(string $crew): void
{
    HrisKaryawan::query()->where('user_id', '!=', $crew)->update(['tanggal_keluar' => '2020-01-01', 'alasan_keluar' => 'RESIGN', 'tanggal_gabung' => null]);
}

function gajiIzin(string $uid, string $tanggal, string $jenis, ?bool $dibayar = null): void
{
    HrisPengajuan::query()->create(['user_id' => $uid, 'jenis' => $jenis, 'tgl_mulai' => $tanggal, 'tgl_selesai' => $tanggal,
        'hari' => 1, 'alasan' => 'uji', 'status' => HrisPengajuan::DISETUJUI, 'izin_dibayar' => $dibayar]);
}

function gajiMasuk(string $uid, string $tanggal): void
{
    [$y, $m, $d] = array_map('intval', explode('-', $tanggal));
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => $tanggal, 'arah' => 'MASUK', 'blok' => 1,
        'status' => 'VALID', 'waktu' => hrisMs($y, $m, $d, 8, 0), 'shift_mulai' => '08:00']);
}

function gajiDraf(string $crew, array $in = []): array
{
    $d = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-09', $in);

    return collect($d['baris'])->firstWhere('user_id', $crew);
}

it('lets HR manage izin kinds and crew read only the active ones', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    hrisMakeHr('u-admin');
    hrisIzinJenisId();

    $baru = $this->postJson('/api/v1/hris/izin-jenis', ['nama' => 'Duka', 'dibayar' => true, 'wajib_bukti' => false], $h)
        ->assertOk()->json('data');
    expect($baru)->toMatchArray(['nama' => 'Duka', 'dibayar' => true, 'wajib_bukti' => false, 'aktif' => true]);

    $this->postJson('/api/v1/hris/izin-jenis', ['nama' => 'Duka'], $h)->assertStatus(422);
    $this->putJson('/api/v1/hris/izin-jenis/'.$baru['id'], ['aktif' => false], $h)->assertOk()
        ->assertJsonPath('data.dibayar', true)->assertJsonPath('data.aktif', false);

    $aktif = $this->getJson('/api/v1/hris/izin-jenis', $h)->assertOk()->json('data');
    $semua = $this->getJson('/api/v1/hris/izin-jenis?semua=1', $h)->assertOk()->json('data');
    expect(array_column($aktif, 'nama'))->not->toContain('Duka')
        ->and(array_column($semua, 'nama'))->toContain('Duka', 'Sakit');
});

it('refuses crew managing izin kinds', function () {
    $crew = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];

    $this->getJson('/api/v1/hris/izin-jenis', $crew)->assertOk();
    $this->postJson('/api/v1/hris/izin-jenis', ['nama' => 'Liburan'], $crew)->assertStatus(403);
});

it('needs an active kind on an IZIN and follows its proof setting', function () {
    Carbon::setTestNow('2026-11-02 10:00:00');
    try {
        $uid = 'u-dwipa';
        $svc = app(HrisRequestService::class);
        $dasar = ['jenis' => 'IZIN', 'dari' => '2026-11-02', 'alasan' => 'uji'];

        expect(fn () => $svc->create(hrisMe($uid), $dasar))->toThrow('Pilih jenis izin');
        expect(fn () => $svc->create(hrisMe($uid), $dasar + ['izin_jenis_id' => hrisIzinJenisId()]))->toThrow('wajib melampirkan bukti');

        $lainnya = hrisIzinJenisId('Lainnya');
        HrisIzinJenis::query()->whereKey($lainnya)->update(['wajib_bukti' => false]);
        $row = $svc->create(hrisMe($uid), $dasar + ['izin_jenis_id' => $lainnya]);
        expect($row->izin_jenis_nama)->toBe('Lainnya')->and($row->izin_dibayar)->toBeNull();

        HrisIzinJenis::query()->whereKey($lainnya)->update(['aktif' => false]);
        expect(fn () => $svc->create(hrisMe($uid), $dasar + ['izin_jenis_id' => $lainnya, 'dari' => '2026-11-03']))->toThrow('Pilih jenis izin');
    } finally {
        Carbon::setTestNow();
    }
});

it('freezes paid-or-not at approval so a later edit moves nothing', function () {
    $crew = gajiSiap();
    $row = HrisPengajuan::query()->create(['user_id' => $crew, 'jenis' => 'IZIN', 'tgl_mulai' => '2027-01-11', 'tgl_selesai' => '2027-01-11',
        'hari' => 1, 'alasan' => 'uji', 'status' => HrisPengajuan::MENUNGGU, 'izin_jenis_id' => hrisIzinJenisId(), 'izin_jenis_nama' => 'Sakit']);
    HrisIzinJenis::query()->whereKey($row->izin_jenis_id)->update(['tanpa_kepala' => false]);

    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $row->fresh(), HrisPengajuan::DISETUJUI, 'ok');
    app(HrisRequestService::class)->decide(hrisMe('u-admin'), $row->fresh(), HrisPengajuan::DISETUJUI, 'acc');
    expect($row->fresh()->izin_dibayar)->toBeTrue();

    HrisIzinJenis::query()->where('nama', 'Sakit')->update(['dibayar' => false]);
    expect($row->fresh()->izin_dibayar)->toBeTrue();
});

it('drafts from the recap: leave and paid izin are paid, alfa and unpaid izin are not', function () {
    $crew = gajiSiap();
    foreach (['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-07'] as $t) {
        hrisPlantShift($crew, $t, 'PAGI', '08:00', '17:00');
    }
    gajiMasuk($crew, '2026-09-01');
    gajiIzin($crew, '2026-09-03', 'IZIN', true);
    gajiIzin($crew, '2026-09-04', 'IZIN', false);
    gajiIzin($crew, '2026-09-07', 'CUTI');

    $b = gajiDraf($crew);
    $r = $b['rincian_hadir'];

    expect($b['sumber_hadir'])->toBe('absensi')
        ->and($r)->toMatchArray(['izin_dibayar' => 1, 'izin_tak_dibayar' => 1, 'cuti' => 1])
        ->and((float) $b['hari_dibayar'])->toBe((float) ($r['hari_kerja'] - $r['alpa_hari'] - 1))
        ->and($b['pokok'])->toBeLessThan(3000000);
});

it('keeps an HR override per field and marks the line manual', function () {
    $crew = gajiSiap();
    hrisPlantShift($crew, '2026-09-02', 'PAGI', '08:00', '17:00');

    $b = gajiDraf($crew, ['baris' => [['user_id' => $crew, 'alpa_hari' => 0, 'hari_kerja' => 26, 'hadir' => 26]]]);

    expect($b['sumber_hadir'])->toBe('manual')->and($b['alpa_hari'])->toBe(0)->and((float) $b['hari_dibayar'])->toBe(26.0)
        ->and($b['pokok'])->toBe(3000000);
});

it('pays the meal allowance from the recap and ignores the structure Makan nominal', function () {
    $crew = gajiSiap();
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 3000000,
        'tunjangan' => [['nama' => 'Makan', 'nominal' => 999999, 'kena_pajak' => true, 'kena_bpjs' => false]]], 'test');
    app(HrisMealService::class)->saveTarif(['divisi' => '*', 'grade' => '', 'nominal' => 20000, 'berlaku_dari' => '2026-01-01'], 'test');
    hrisPlantShift($crew, '2026-09-01', 'PAGI', '08:00', '17:00');
    gajiMasuk($crew, '2026-09-01');
    $hari = count(app(HrisMealService::class)->hadirDates($crew, '2026-09'));

    $b = gajiDraf($crew);

    expect($b['hari_makan'])->toBe($hari)
        ->and($b['uang_makan'])->toBe($hari * app(HrisMealService::class)->barisUntuk($crew, '2026-09')['nominal'])
        ->and($b['transport_makan'])->toBe($b['uang_makan']);
});

it('reports late attendance after approval as a drifted draft', function () {
    Carbon::setTestNow('2027-06-01 10:00:00');
    $crew = gajiSiap();
    gajiHanyaKru($crew);
    hrisPlantShift($crew, '2026-09-02', 'PAGI', '08:00', '17:00');
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe('u-admin'), '2026-09', []);
    hrisSetujuFinance('2026-09');
    gajiIzin($crew, '2026-09-02', 'IZIN', true);

    expect($svc->baca(hrisMe('u-admin'), '2026-09')['draf_berubah'])->toBeTrue();
    expect(fn () => hrisKunciRun('2026-09'))->toThrow('berubah setelah persetujuan');
});

it('marks days outside employment and keeps a leaver of that month in the recap', function () {
    $crew = gajiSiap();
    HrisKaryawan::query()->where('user_id', $crew)->update(['tanggal_gabung' => '2026-09-10', 'tanggal_keluar' => '2026-09-20', 'alasan_keluar' => 'RESIGN']);

    $line = collect(app(HrisRekapAbsensiService::class)->rekap('2026-09')['baris'])->firstWhere('user_id', $crew);

    expect($line['hari']['2026-09-09']['status'])->toBe('LUAR_MASA')
        ->and($line['hari']['2026-09-21']['status'])->toBe('LUAR_MASA')
        ->and($line['hari']['2026-09-10']['status'])->not->toBe('LUAR_MASA')
        ->and($line['hari_aktif'])->toBe(11)->and($line['hari_bulan'])->toBe(30);
    expect(collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])->firstWhere('user_id', $crew))->toBeNull();
});

it('leaves someone already gone out of the run unless still owed', function () {
    $crew = gajiSiap();
    HrisKaryawan::query()->where('user_id', $crew)->update(['tanggal_gabung' => null, 'tanggal_keluar' => '2026-08-31', 'alasan_keluar' => 'RESIGN']);
    $svc = app(HrisPayrollRunService::class);

    expect(collect($svc->susun(hrisMe('u-admin'), '2026-09', [])['baris'])->firstWhere('user_id', $crew))->toBeNull();

    $svc->rapel(hrisMe('u-admin'), '2026-08', ['user_id' => $crew, 'selisih' => 50000]);
    $b = gajiDraf($crew);

    expect($b['sumber_hadir'])->toBe('keluar')->and($b['pokok'])->toBe(0)->and($b['thp'])->toBe(50000);
});

it('lists employed people without a structure and blocks the lock on them', function () {
    Carbon::setTestNow('2027-06-01 10:00:00');
    $crew = gajiSiap();
    $svc = app(HrisPayrollRunService::class);
    $d = $svc->susun(hrisMe('u-admin'), '2026-09', []);

    expect(array_column($d['peringatan']['tanpa_struktur'], 'user_id'))->not->toContain($crew)
        ->and($d['peringatan']['tanpa_struktur'])->not->toBeEmpty()
        ->and(array_column($d['prasyarat'], 'kode'))->toContain('tanpa_struktur');

    hrisSetujuFinance('2026-09');
    expect(fn () => hrisKunciRun('2026-09'))->toThrow('belum punya struktur');

    // A zero structure settles it: HR has decided that person is paid nothing here.
    foreach ($d['peringatan']['tanpa_struktur'] as $o) {
        app(HrisPayrollStrukturService::class)->simpanStruktur($o['user_id'], ['pokok' => 0], 'test');
    }
    $svc->susun(hrisMe('u-admin'), '2026-09', []);
    hrisSetujuFinance('2026-09');
    expect(hrisKunciRun('2026-09')['status'])->toBe('TERKUNCI');
});

it('reads probation from the employee record, not the structure flag', function () {
    $crew = gajiSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 0, 'alpaPerHari' => 50000]], 'test');
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 3000000, 'probation' => true], 'test');
    $baris = ['baris' => [['user_id' => $crew, 'hadir' => 26, 'hari_kerja' => 26, 'alpa_hari' => 1]]];

    HrisKaryawan::query()->where('user_id', $crew)->update(['status_kerja' => 'TETAP']);
    expect(gajiDraf($crew, $baris)['denda_alpa'])->toBe(0);

    HrisKaryawan::query()->where('user_id', $crew)->update(['status_kerja' => 'PROBATION']);
    expect(gajiDraf($crew, $baris)['denda_alpa'])->toBe(50000);
});

it('does not need a bank account to lock', function () {
    Carbon::setTestNow('2027-06-01 10:00:00');
    $crew = gajiSiap();
    gajiHanyaKru($crew);
    $svc = app(HrisPayrollRunService::class);

    expect($svc->susun(hrisMe('u-admin'), '2026-09', [])['prasyarat'])->toBe([]);
});

it('blocks the lock on an unfinished month and on every open queue', function () {
    Carbon::setTestNow('2026-09-15 10:00:00');
    $crew = gajiSiap();
    gajiHanyaKru($crew);
    $svc = app(HrisPayrollRunService::class);
    expect(array_column($svc->susun(hrisMe('u-admin'), '2026-09', [])['prasyarat'], 'kode'))->toBe(['bulan_belum_selesai']);

    Carbon::setTestNow('2027-06-01 10:00:00');
    HrisKetukan::query()->create(['user_id' => $crew, 'tanggal_kerja' => '2026-09-02', 'arah' => 'MASUK', 'blok' => 1,
        'status' => 'MENUNGGU', 'waktu' => hrisMs(2026, 9, 2, 8, 0), 'shift_mulai' => '08:00']);
    HrisPengajuan::query()->create(['user_id' => $crew, 'jenis' => 'CUTI', 'tgl_mulai' => '2026-09-30', 'tgl_selesai' => '2026-10-01',
        'hari' => 2, 'alasan' => 'uji', 'status' => HrisPengajuan::MENUNGGU_HRD]);
    HrisKoreksiAbsen::query()->create(['user_id' => $crew, 'tanggal_kerja' => '2026-09-03', 'arah' => 'MASUK', 'blok' => 1,
        'jam' => '08:00', 'alasan' => 'uji', 'status' => HrisKoreksiAbsen::MENUNGGU, 'diajukan_at' => hrisMs(2026, 9, 4, 8, 0), 'idempotency_key' => 'uji-prasyarat']);

    expect(array_column($svc->susun(hrisMe('u-admin'), '2026-09', [])['prasyarat'], 'kode'))
        ->toBe(['ketukan_menunggu', 'pengajuan_menunggu', 'koreksi_menunggu']);
});

it('locks the attendance period with the run, so corrections go through rapel', function () {
    Carbon::setTestNow('2027-06-01 10:00:00');
    $crew = gajiSiap();
    gajiHanyaKru($crew);
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe('u-admin'), '2026-09', []);
    hrisSetujuFinance('2026-09');
    hrisKunciRun('2026-09');

    expect(app(HrisMealService::class)->terkunci('2026-09'))->toBeTrue();
    expect(fn () => app(HrisPeriodeKunci::class)->pastikanTerbuka('2026-09-10'))->toThrow('rapel');
});

it('accepts a period HR already locked', function () {
    Carbon::setTestNow('2027-06-01 10:00:00');
    $crew = gajiSiap();
    gajiHanyaKru($crew);
    app(HrisMealService::class)->kunci('2026-09', 'HR');
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe('u-admin'), '2026-09', []);
    hrisSetujuFinance('2026-09');

    expect(hrisKunciRun('2026-09')['status'])->toBe('TERKUNCI');
});
