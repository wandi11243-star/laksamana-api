<?php

use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKeputusanService;
use App\Modules\Hris\Services\HrisKlaimService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisLemburService;
use App\Modules\Hris\Services\HrisMasterBawaan;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisProfilService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Hris\Services\HrisShiftService;
use App\Modules\Hris\Services\HrisUbahShiftService;
use App\Modules\Jadwal\Services\JadwalService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * GET /hris/kelola/keputusan/jumlah: the sidebar badge. Every kind must equal
 * what the web derived from the original list endpoints for the same caller
 * (see laksamana-hris apps/web/src/lib/keputusan.ts), so each test seeds
 * waiting items of every kind and compares against those endpoints over HTTP.
 * One HTTP identity per test; data is planted through the services.
 */

const KP_KEPALA = 'u-arif';
const KP_LAIN = 'u-dwipa';

/** @return array{0:string,1:string} last month and this month (WIB), YYYY-MM */
function kpBulan(): array
{
    $ini = CarbonImmutable::createFromFormat('!Y-m-d', hrisToday())->startOfMonth();

    return [$ini->subMonthNoOverflow()->format('Y-m'), $ini->format('Y-m')];
}

/** Plant one waiting item of each kind, inside and outside the Kepala's division. */
function kpSeed(): void
{
    Http::fake();
    hrisSettings(['tanpaShiftBoleh' => true]);
    app(HrisImporKaryawanService::class)->impor('test');
    app(HrisMasterBawaan::class)->pastikan();
    hrisMakeHr('u-admin');
    $bar = hrisBarCrew();
    if ($bar === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    [$lalu, $ini] = kpBulan();

    // absen: queued punches (outside the area), one in bar, one elsewhere.
    app(HrisAttendanceService::class)->saveLocation(
        ['nama' => 'Outlet', 'lat' => -6.2, 'lng' => 106.8, 'radius' => 120, 'aktif' => true]);
    foreach ([$bar, KP_LAIN] as $uid) {
        app(HrisAttendanceService::class)->recordPunch(hrisMe($uid),
            ['arah' => 'MASUK', 'lat' => -6.0, 'lng' => 107.5, 'alasan' => 'dinas luar'], hrisMs(2026, 10, 20, 9, 0));
    }

    // pengajuan: one forwarded to HRD (bar), two waiting for a head.
    foreach ([[$bar, '02'], [KP_LAIN, '03'], ['u-yuzaalfarel', '04']] as [$uid, $tgl]) {
        app(HrisBalanceService::class)->adjust('test', $uid, 'CUTI', 12, 'Saldo awal Talenta');
        $row = app(HrisRequestService::class)->create(hrisMe($uid),
            ['jenis' => 'CUTI', 'dari' => "2026-11-$tgl", 'sampai' => "2026-11-$tgl", 'alasan' => 'Urusan']);
        if ($uid === $bar) {
            app(HrisRequestService::class)->decide(hrisMe(KP_KEPALA), $row, 'DISETUJUI', 'ok');
        }
    }

    // koreksi + ubah: a Kepala's own request has no head, so it waits for HR.
    $kemarin = date('Y-m-d', strtotime(hrisToday().' -1 day'));
    app(HrisKoreksiAbsenService::class)->ajukan(hrisMe(KP_KEPALA),
        ['tanggal_kerja' => $kemarin, 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out uji', 'idempotency_key' => 'kp-k1']);
    app(HrisKoreksiAbsenService::class)->ajukan(hrisMe($bar),
        ['tanggal_kerja' => $kemarin, 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out uji', 'idempotency_key' => 'kp-k2']);
    $depan = date('Y-m-d', strtotime(hrisToday().' +2 days'));
    app(JadwalService::class)->saveCells([['u' => KP_KEPALA, 'd' => $depan, 't' => 'PAGI', 'm' => '', 's' => '']],
        [], 'test', ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);
    app(HrisUbahShiftService::class)->ajukan(hrisMe(KP_KEPALA),
        ['tanggal_kerja' => $depan, 'shift_baru' => kpShiftLain(KP_KEPALA),
            'alasan' => 'Tukar shift uji', 'idempotency_key' => 'kp-u1']);

    // profil
    $profil = app(HrisProfilService::class);
    foreach ([['u-yuzaalfarel', '0811000001'], [$bar, '0811000002']] as [$uid, $hp]) {
        $profil->ajukan(hrisMe($uid), ['perubahan' => ['no_hp' => $hp],
            'revisi_profil' => $profil->profil(hrisMe($uid))['revisi_profil'], 'idempotency_key' => 'kp-p-'.$uid]);
    }

    // lembur + klaim: both months, bar and elsewhere, plus one settled (not counted).
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['tarifLemburJam' => 15000, 'maksLemburJamHari' => 4, 'jabatanEligible' => [], 'plafonKlaim' => 3000000], 'test');
    foreach ([$lalu, $ini] as $b) {
        foreach ([$bar, KP_LAIN] as $uid) {
            app(HrisLemburService::class)->create(hrisMe($uid), ['tanggal' => "$b-05", 'mulai' => '18:00',
                'selesai' => '20:00', 'alasan' => 'Kebut event', 'pra_setuju' => true, 'dispensasi' => true]);
            app(HrisKlaimService::class)->create(hrisMe($uid), ['tanggal' => "$b-05", 'kategori' => 'BBM',
                'nominal' => 100000, 'struk' => hrisFoto(), 'struk_nama' => 's.jpg']);
        }
    }
    HrisLembur::query()->orderBy('id')->first()?->update(['status' => 'DITOLAK']);
}

function kpShiftLain(string $uid): string
{
    foreach (app(HrisShiftService::class)->list() as $x) {
        if ($x['kode'] !== 'PAGI' && $x['aktif'] && ! $x['libur'] && ! in_array($x['kode'], ['OFF', 'CUTI', 'IZIN'], true)) {
            return (string) $x['kode'];
        }
    }
    throw new RuntimeException('no target shift in fixtures');
}

/** What the web computed from the original endpoints (a 403 counts as 0). */
function kpAsli(array $h): array
{
    $get = fn (string $url) => test()->getJson('/api/v1/hris/'.$url, $h);
    $len = fn ($r, string $path) => $r->status() === 403 ? 0 : count($r->assertOk()->json($path) ?? []);
    [$lalu, $ini] = kpBulan();

    $unik = function (string $kind) use ($get, $lalu, $ini) {
        $baris = [];
        foreach ([$lalu, $ini] as $b) {
            $r = $get("$kind?bulan=$b");
            if ($r->status() === 403) {
                return 0;
            }
            foreach ($r->assertOk()->json('data') as $x) {
                $baris[$x['id']] = $x['status'];
            }
        }

        return count(array_filter($baris, fn ($s) => ! in_array($s, ['DISETUJUI', 'DITOLAK'], true)));
    };

    $pengajuan = [];
    foreach (['MENUNGGU', 'MENUNGGU_HRD'] as $s) {
        foreach ($get("requests?status=$s&per_page=100")->assertOk()->json('data') as $x) {
            $pengajuan[$x['id']] = true;
        }
    }

    $a = [
        'absen' => $len($get('queue'), 'data'),
        'koreksi' => $len($get('kelola/koreksi-absen?status=MENUNGGU&per_page=1'), 'meta.menunggu_hr'),
        'pengajuan' => count($pengajuan),
        'ubah' => $len($get('kelola/roster/riwayat?per_page=1'), 'data.menunggu_hr'),
        'profil' => $len($get('kelola/perubahan-profil?status=MENUNGGU&per_page=100'), 'data'),
        'lembur' => $unik('lembur'),
        'klaim' => $unik('klaim'),
        // DW dadakan (#427 phase 3) has no original endpoint; DwDadakanTest covers it.
        'dw_dadakan' => 0,
        'dw_koreksi' => 0,
    ];
    $a['total'] = array_sum($a);

    return $a;
}

function kpJumlah(array $h): array
{
    return test()->getJson('/api/v1/hris/kelola/keputusan/jumlah', $h)->assertOk()->json('data');
}

it('matches the original endpoints for HR', function () {
    kpSeed();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    $asli = kpAsli($h);
    $baru = kpJumlah($h);

    expect($baru)->toBe($asli);
    foreach (['absen', 'koreksi', 'pengajuan', 'ubah', 'profil', 'lembur', 'klaim'] as $k) {
        expect($baru[$k])->toBeGreaterThan(0, $k);
    }
});

it('matches the original endpoints for a Kepala Divisi, 0 for HR-only kinds', function () {
    kpSeed();
    $h = ['Authorization' => 'Bearer '.hrisToken(KP_KEPALA)];

    $asli = kpAsli($h);
    $baru = kpJumlah($h);

    expect($baru)->toBe($asli)
        ->and($baru['koreksi'])->toBe(0)->and($baru['ubah'])->toBe(0)->and($baru['profil'])->toBe(0)
        ->and($baru['absen'])->toBeGreaterThan(0)
        ->and($baru['pengajuan'])->toBeGreaterThan(0)
        ->and($baru['lembur'])->toBeGreaterThan(0)
        ->and($baru['klaim'])->toBeGreaterThan(0);

    // HR sees strictly more than a head in the kinds the head may see.
    expect($baru['klaim'])->toBeLessThan(4);
});

it('gives plain crew their own scope only, without errors', function () {
    kpSeed();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')];

    $asli = kpAsli($h);
    $baru = kpJumlah($h);

    expect($baru)->toBe($asli)
        ->and($baru['absen'])->toBe(0)->and($baru['koreksi'])->toBe(0)->and($baru['ubah'])->toBe(0)
        ->and($baru['profil'])->toBe(0)->and($baru['lembur'])->toBe(0)->and($baru['klaim'])->toBe(0);
});

it('turns a failing source into null, a 403 into 0, and totals only the known kinds', function () {
    $hitung = new ReflectionMethod(HrisKeputusanService::class, 'hitung');
    $svc = app(HrisKeputusanService::class);

    expect($hitung->invoke($svc, fn () => 7))->toBe(7)
        ->and($hitung->invoke($svc, fn () => throw new HrisError('forbidden', 'x', 403)))->toBe(0)
        ->and($hitung->invoke($svc, fn () => throw new HrisError('server', 'x', 500)))->toBeNull()
        ->and($hitung->invoke($svc, fn () => throw new RuntimeException('boom')))->toBeNull();

    kpSeed();
    $out = $svc->jumlah(hrisMe('u-admin'));
    $jenis = array_diff_key($out, ['total' => 1]);
    expect($out['total'])->toBe(array_sum(array_filter($jenis, fn ($v) => $v !== null)));
});

it('requires a token', function () {
    test()->getJson('/api/v1/hris/kelola/keputusan/jumlah')->assertUnauthorized();
});
