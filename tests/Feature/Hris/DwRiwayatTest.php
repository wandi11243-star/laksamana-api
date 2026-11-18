<?php

use App\Auth\OfficeAccess;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisDwKehadiranService;
use App\Modules\Hris\Services\HrisDwKoreksiService;
use App\Modules\Hris\Services\HrisDwRiwayatService;
use App\Modules\Hris\Services\HrisKeputusanService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisUpahHarianService;
use App\Support\Modules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Dw/helpers.php';

/*
 * #427 phase 4: a DW's own riwayat, weekly pay and corrections, and HRD's queue.
 * Dates are relative to today.
 */

beforeEach(function () {
    Storage::fake('local');
    hrisSettings(['absenDw' => ['mulai' => drHari(-20), 'divisi' => []]]);
    $st = (object) ['tarif' => (object) ['Waiter' => 100000], 'jamDasar' => 6, 'tambahanPanjang' => 20000,
        'hr' => ['u-rizkiarfan'], 'bayarLunas' => (object) []];
    $kid = DwService::onCore() ? 'legacy_id' : 'id';
    Modules::db('dw')->update("UPDATE dw_setting SET `data` = ? WHERE `$kid` = '1'", [json_encode($st)]);
});

function drHari(int $n): string
{
    return gmdate('Y-m-d', time() + 7 * 3600 + $n * 86400);
}

function drMs(string $tgl, string $jam): int
{
    return (int) (CarbonImmutable::parse($tgl.' '.$jam.':00', 'Asia/Jakarta')->timestamp * 1000);
}

function drSenin(string $tgl): string
{
    return HrisUpahHarianService::seninDari($tgl);
}

/** @return array{0:string,1:array{id:string,name:string,pool:string},2:array{login:string,pin:string}} */
function drDw(string $hp, string $pool = 'dr-a'): array
{
    $id = app(DwService::class)->savePekerja(['nama' => 'Riwayat '.$hp, 'hp' => $hp, 'divisi' => 'floor',
        'posisi' => 'Waiter', 'status' => 'AKTIF'], 'HR Uji')['id'];
    $akun = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $me = ['id' => HrisDwAkun::principalId($id), 'name' => 'Riwayat '.$hp, 'pool' => $pool];
    app(HrisAttendanceService::class)->enrol($me, ['descriptor' => hrisWajahSeed($pool),
        'model' => 'sface-2021dec-int8', 'consent' => true, 'foto' => hrisFoto()]);

    return [$id, $me, ['login' => $akun['login'], 'pin' => $akun['pin']]];
}

function drKetuk(array $me, string $arah, string $tgl, string $jam): array
{
    return app(HrisAttendanceService::class)->recordPunch($me,
        hrisWajahPunch($me['pool'], $arah, ['alasan' => 'Dipanggil']), drMs($tgl, $jam))['punch'];
}

function drHrd(string $uid = 'u-rizkiarfan'): array
{
    $a = app(OfficeAccess::class);

    return $a->profile($a->userById($uid));
}

function drAjuan(string $dwId, string $tgl, string $m = '08:00', string $s = '17:00'): string
{
    $dw = app(DwService::class);
    $id = $dw->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => $m, 's' => $s, 'divisi' => 'floor', 'posisi' => 'Waiter'], 'HR Uji')['row']['id'];
    $dw->decideAjuan($id, 'DISETUJUI', '', 'HR Uji');

    return $id;
}

function drAjukan(array $me, string $ajuan, string $jenis, string $jam, string $alasan = 'Saya sudah datang'): array
{
    $svc = app(HrisDwKoreksiService::class);

    return $svc->ajukan($me['id'], $me['name'], ['ajuan_id' => $ajuan, 'jenis' => $jenis,
        $jenis === 'HADIR' ? 'jam_masuk' : 'jam_pulang' => $jam, 'alasan' => $alasan]);
}

function drAjuanRow(string $id): array
{
    $kid = DwService::onCore() ? 'legacy_id' : 'id';

    return (array) Modules::db('dw')->selectOne("SELECT * FROM dw_ajuan WHERE `$kid` = ?", [$id]);
}

it('builds the month riwayat with ringkasan, dadakan and the koreksi state', function () {
    [$id, $me] = drDw('081400000001');
    $d1 = drHari(-4);
    $d2 = drHari(-3);
    $dd = drHari(-2);
    $a1 = drAjuan($id, $d1);
    $a2 = drAjuan($id, $d2);
    drKetuk($me, 'MASUK', $d1, '08:00');
    drKetuk($me, 'PULANG', $d1, '17:00');
    app(DwService::class)->setHadirOtomatis($a2, 'ALFA', 'Tidak absen masuk', true);
    drKetuk($me, 'MASUK', $dd, '09:00'); // dadakan: no assignment that day
    drAjukan($me, $a2, 'HADIR', '08:10');

    $r = app(HrisDwRiwayatService::class)->bulan($me['id'], substr($d1, 0, 7));
    // A month boundary may push some of the days out of the asked month: read the whole window.
    $semua = collect($r['rows']);
    if (substr($d1, 0, 7) !== substr($dd, 0, 7)) {
        $semua = $semua->merge(app(HrisDwRiwayatService::class)->bulan($me['id'], substr($dd, 0, 7))['rows']);
    }
    $row1 = $semua->firstWhere('ajuan_id', $a1);
    $row2 = $semua->firstWhere('ajuan_id', $a2);
    $rowDd = $semua->firstWhere('tgl', $dd);
    expect($row1)->toMatchArray(['hadir' => 'HADIR', 'hadir_sumber' => 'ABSEN', 'dadakan' => false, 'koreksi' => null, 'boleh_koreksi' => true])
        ->and($row1['absen'])->toMatchArray(['masuk' => '08:00', 'pulang' => '17:00', 'lupa_pulang' => false])
        ->and($row2)->toMatchArray(['hadir' => 'ALFA', 'boleh_koreksi' => false])
        ->and($row2['koreksi'])->toMatchArray(['jenis' => 'HADIR', 'status' => 'MENUNGGU'])
        ->and($rowDd)->toMatchArray(['ajuan_id' => null, 'dadakan' => true, 'status_dadakan' => 'MENUNGGU', 'boleh_koreksi' => false])
        ->and($rowDd['absen']['masuk'])->toBe('09:00');
    expect(array_keys($r))->toBe(['bulan', 'ringkasan', 'rows'])
        ->and(array_keys($r['ringkasan']))->toBe(['shift', 'hadir', 'telat', 'alfa', 'belum', 'lupa_pulang', 'dadakan']);
    // Newest first.
    $tgls = array_column($r['rows'], 'tgl');
    $urut = $tgls;
    rsort($urut);
    expect($tgls)->toBe($urut);
    expect(hrisError(fn () => app(HrisDwRiwayatService::class)->bulan($me['id'], '2026-13'))->errorCode)->toBe('validation_failed');
});

it('gives the DW the same weekly numbers as the HR Upah harian screen', function () {
    [$id, $me] = drDw('081400000002');
    [$id2] = drDw('081400000003', 'dr-b');
    $d = drHari(-3);
    $d2 = $d;
    $a1 = drAjuan($id, $d);
    $a2 = drAjuan($id, $d2, '18:00', '22:00');
    drAjuan($id2, $d);
    app(DwService::class)->saveHadir($a2, 'ALFA', 'Tidak datang', 'HRD Uji');

    $upah = app(HrisUpahHarianService::class);
    $senin = drSenin($d);
    $hr = $upah->minggu(drHrd(), $senin);
    $orang = collect($hr['tujuan'])->flatMap(fn ($t) => $t['orang'])->firstWhere('dw_id', $id);
    $saya = $upah->upahSaya($id, $d);

    expect($saya['minggu'])->toBe(['dari' => $senin, 'sampai' => $hr['sampai']])
        ->and($saya['total'])->toBe($orang['total'])
        ->and($saya['shift_dibayar'])->toBe($orang['shift']);
    $rinci = collect($saya['rincian'])->keyBy('ajuan_id');
    expect($rinci[$a1])->toMatchArray(['tarif' => 100000, 'tambahan' => 20000, 'jumlah' => 120000, 'dibayar' => true])
        ->and($rinci[$a2])->toMatchArray(['jumlah' => 0, 'hadir' => 'ALFA', 'dibayar' => false])
        ->and($saya['total'])->toBe(120000)
        ->and($saya['status_bayar'])->toBe('BELUM')->and($saya['catatan_bayar'])->toBeNull();
    // Nothing of the other DW or the bank leaks.
    expect(json_encode($saya))->not->toContain($id2)->not->toContain('bayar_nomor');

    $kunci = collect($hr['tujuan'])->first(fn ($t) => collect($t['orang'])->contains('dw_id', $id))['kunci'];
    app(DwService::class)->tandaiBayar($senin, $kunci, true, 'HRD Uji');
    $lunas = $upah->upahSaya($id, $d2);
    expect($lunas['status_bayar'])->toBe('LUNAS')->and($lunas['catatan_bayar'])->toStartWith('Ditransfer ');
    $kosong = $upah->upahSaya($id, drHari(-30));
    expect($kosong)->toMatchArray(['total' => 0, 'shift_dibayar' => 0, 'rincian' => [], 'status_bayar' => 'BELUM']);
});

it('pays a HADIR correction once HRD approves, as MANUAL, and the ALFA job leaves it alone', function () {
    [$id, $me] = drDw('081400000004');
    $d = drHari(-3);
    $aj = drAjuan($id, $d);
    $kehadiran = app(HrisDwKehadiranService::class);
    $kehadiran->proses(false);
    expect(drAjuanRow($aj))->toMatchArray(['hadir' => 'ALFA', 'hadir_oleh' => 'ABSEN']);

    $k = drAjukan($me, $aj, 'HADIR', '08:05');
    expect($k)->toMatchArray(['ajuan_id' => $aj, 'tgl' => $d, 'jenis' => 'HADIR', 'jam_masuk' => '08:05', 'jam_pulang' => null,
        'alasan' => 'Saya sudah datang', 'status' => 'MENUNGGU', 'catatan_hrd' => null]);
    expect(app(HrisUpahHarianService::class)->upahSaya($id, $d)['total'])->toBe(0);

    $hrd = drHrd();
    $q = app(HrisDwKoreksiService::class)->daftar($hrd);
    expect($q)->toHaveCount(1)
        ->and($q[0])->toMatchArray(['nama' => 'Riwayat 081400000004', 'jenis' => 'HADIR', 'tgl' => $d])
        ->and($q[0]['ajuan'])->toMatchArray(['hadir' => 'ALFA', 'posisi' => 'Waiter', 'mulai' => '08:00']);

    $out = app(HrisDwKoreksiService::class)->putus($hrd, $k['id'], ['keputusan' => 'SETUJU', 'catatan' => 'Benar']);
    expect($out)->toMatchArray(['status' => 'DISETUJUI', 'catatan_hrd' => 'Benar'])
        ->and($out['ajuan'])->toMatchArray(['hadir' => 'HADIR', 'hadir_sumber' => 'MANUAL']);
    expect(drAjuanRow($aj))->toMatchArray(['hadir' => 'HADIR', 'hadir_oleh' => $hrd['name'], 'hadir_nota' => 'Koreksi: masuk 08:05']);
    $p = HrisKetukan::query()->where('user_id', $me['id'])->where('arah', 'MASUK')->first();
    expect($p->status)->toBe('VALID')->and($p->info['ajuan_id'])->toBe($aj);
    expect(app(HrisUpahHarianService::class)->upahSaya($id, $d)['total'])->toBe(120000);

    $kehadiran->proses(false);
    expect(drAjuanRow($aj))->toMatchArray(['hadir' => 'HADIR', 'hadir_oleh' => $hrd['name']]);
    // Deciding again is idempotent for the same verdict, a conflict for the other.
    expect(app(HrisDwKoreksiService::class)->putus($hrd, $k['id'], ['keputusan' => 'SETUJU'])['status'])->toBe('DISETUJUI');
    expect(hrisError(fn () => app(HrisDwKoreksiService::class)->putus($hrd, $k['id'], ['keputusan' => 'TOLAK', 'catatan' => 'x']))->errorCode)->toBe('already_decided');
});

it('fixes a forgotten clock-out with a PULANG correction and clears lupa_pulang', function () {
    [$id, $me] = drDw('081400000005');
    $d = drHari(-3);
    $aj = drAjuan($id, $d);
    drKetuk($me, 'MASUK', $d, '08:00');
    app(HrisDwKehadiranService::class)->proses(false);
    $riwayat = app(HrisDwRiwayatService::class);
    $baris = fn () => collect($riwayat->bulan($me['id'], substr($d, 0, 7))['rows'])->firstWhere('ajuan_id', $aj);
    expect($baris()['absen'])->toMatchArray(['masuk' => '08:00', 'pulang' => null, 'lupa_pulang' => true])
        ->and($baris()['boleh_koreksi'])->toBeTrue();

    $k = drAjukan($me, $aj, 'PULANG', '17:10', 'Lupa tap pulang');
    expect($k)->toMatchArray(['jenis' => 'PULANG', 'jam_pulang' => '17:10', 'jam_masuk' => null]);
    app(HrisDwKoreksiService::class)->putus(drHrd(), $k['id'], ['keputusan' => 'SETUJU']);

    expect($baris()['absen'])->toMatchArray(['masuk' => '08:00', 'pulang' => '17:10', 'lupa_pulang' => false])
        ->and($baris()['koreksi'])->toMatchArray(['jenis' => 'PULANG', 'status' => 'DISETUJUI']);
    expect(app(HrisDwKehadiranService::class)->proses(false)['lupa_pulang'])->toBe([]);

    // A second correction replaces the recorded PULANG in place (the table is unique per block).
    $k2 = drAjukan($me, $aj, 'PULANG', '16:45', 'Salah jam');
    app(HrisDwKoreksiService::class)->putus(drHrd(), $k2['id'], ['keputusan' => 'SETUJU']);
    expect(HrisKetukan::query()->where('user_id', $me['id'])->where('arah', 'PULANG')->count())->toBe(1)
        ->and($baris()['absen']['pulang'])->toBe('16:45');
});

it('validates a koreksi: window, own shift, eligibility, duplicate, week paid, cancel', function () {
    [$id, $me] = drDw('081400000006');
    [$id2] = drDw('081400000007', 'dr-b');
    $svc = app(HrisDwKoreksiService::class);
    $d = drHari(-2);
    $aj = drAjuan($id, $d);
    app(DwService::class)->setHadirOtomatis($aj, 'ALFA', 'Tidak absen masuk', true);

    $tua = drAjuan($id, drHari(-12));
    expect(hrisError(fn () => drAjukan($me, $tua, 'HADIR', '08:00'))->errorCode)->toBe('terlalu_lama');
    $depan = drAjuan($id, drHari(2));
    expect(hrisError(fn () => drAjukan($me, $depan, 'HADIR', '08:00'))->errorCode)->toBe('tanggal_masa_depan');
    $lain = drAjuan($id2, $d);
    expect(hrisError(fn () => drAjukan($me, $lain, 'HADIR', '08:00'))->errorCode)->toBe('not_found');
    expect(hrisError(fn () => drAjukan($me, 'tidak-ada', 'HADIR', '08:00'))->errorCode)->toBe('not_found');
    expect(hrisError(fn () => $svc->ajukan($me['id'], $me['name'], ['ajuan_id' => $aj, 'jenis' => 'HADIR', 'alasan' => 'x']))->errorCode)->toBe('validation_failed');
    expect(hrisError(fn () => $svc->ajukan($me['id'], $me['name'], ['ajuan_id' => $aj, 'jenis' => 'HADIR', 'jam_masuk' => '08:00', 'alasan' => ' ']))->errorCode)->toBe('validation_failed');
    // PULANG needs a MASUK first.
    expect(hrisError(fn () => drAjukan($me, $aj, 'PULANG', '17:00'))->errorCode)->toBe('belum_masuk');

    $k = drAjukan($me, $aj, 'HADIR', '08:00');
    $e = hrisError(fn () => drAjukan($me, $aj, 'HADIR', '08:30'));
    expect($e->errorCode)->toBe('koreksi_sudah_ada')->and($e->status)->toBe(409);

    // Someone else cannot cancel it; the owner can, then may file again.
    expect(hrisError(fn () => $svc->batal(HrisDwAkun::principalId($id2), 'Lain', $k['id']))->errorCode)->toBe('not_found');
    expect($svc->batal($me['id'], $me['name'], $k['id'])['status'])->toBe('DIBATALKAN');
    expect(hrisError(fn () => $svc->batal($me['id'], $me['name'], $k['id']))->errorCode)->toBe('sudah_final');
    $k2 = drAjukan($me, $aj, 'HADIR', '08:15');
    expect(collect($svc->saya($me['id']))->pluck('status')->all())->toBe(['MENUNGGU', 'DIBATALKAN']);

    // The week gets marked LUNAS: no new request, and the open one cannot be approved.
    $senin = drSenin($d);
    $upah = app(HrisUpahHarianService::class);
    $kunci = HrisUpahHarianService::kunciBayar(app(DwService::class)->pekerjaById($id), $id);
    app(DwService::class)->tandaiBayar($senin, $kunci, true, 'HRD Uji');
    $err = hrisError(fn () => $svc->putus(drHrd(), $k2['id'], ['keputusan' => 'SETUJU']));
    expect($err->errorCode)->toBe('minggu_lunas')->and($err->status)->toBe(422);
    $baru = drAjuan($id, drHari(-1));
    if (drSenin(drHari(-1)) === $senin) {
        expect(hrisError(fn () => drAjukan($me, $baru, 'HADIR', '08:00'))->errorCode)->toBe('minggu_lunas');
    }
    // Rejecting is still possible, and a TOLAK needs a note.
    expect(hrisError(fn () => $svc->putus(drHrd(), $k2['id'], ['keputusan' => 'TOLAK']))->errorCode)->toBe('validation_failed');
    expect($svc->putus(drHrd(), $k2['id'], ['keputusan' => 'TOLAK', 'catatan' => 'Tidak ada bukti']))
        ->toMatchArray(['status' => 'DITOLAK', 'catatan_hrd' => 'Tidak ada bukti']);
    expect(collect($svc->saya($me['id']))->firstWhere('id', $k2['id']))->toMatchArray(['status' => 'DITOLAK', 'catatan_hrd' => 'Tidak ada bukti']);
});

it('keeps the DW queue away from staff queues and counts it for HRD only', function () {
    [$id, $me] = drDw('081400000008');
    $aj = drAjuan($id, drHari(-2));
    drAjukan($me, $aj, 'HADIR', '08:00');

    expect(HrisKoreksiAbsen::query()->staf()->count())->toBe(HrisKoreksiAbsen::query()->count() - 1);
    expect(collect(app(HrisKoreksiAbsenService::class)->antreanKepala(drHrd('u-arif')))->pluck('user_id')->all())->not->toContain($me['id']);
    foreach (['u-rizkiarfan', 'u-arif'] as $uid) {
        $kel = collect(app(HrisKoreksiAbsenService::class)->antreanKepala(drHrd($uid)))->pluck('user_id');
        expect($kel->all())->not->toContain($me['id']);
    }
    $row = HrisKoreksiAbsen::query()->where('user_id', $me['id'])->first();
    // The staff decision route does not see it either.
    expect(hrisError(fn () => app(HrisKoreksiAbsenService::class)->detailPemutus(drHrd(), $row->id))->errorCode)->toBe('not_found');

    $kp = app(HrisKeputusanService::class);
    expect($kp->jumlah(drHrd())['dw_koreksi'])->toBe(1)
        ->and($kp->jumlah(drHrd('u-arif'))['dw_koreksi'])->toBe(0);
    app(HrisDwKoreksiService::class)->putus(drHrd(), $row->id, ['keputusan' => 'TOLAK', 'catatan' => 'Tidak']);
    expect($kp->jumlah(drHrd())['dw_koreksi'])->toBe(0);
});

it('lets only HRD list and decide, and serves the DW routes to a DW token only', function () {
    [$id, $me, $akun] = drDw('081400000009');
    $aj = drAjuan($id, drHari(-2));
    $k = drAjukan($me, $aj, 'HADIR', '08:00');

    expect(hrisError(fn () => app(HrisDwKoreksiService::class)->daftar(drHrd('u-arif')))->errorCode)->toBe('forbidden');
    expect(hrisError(fn () => app(HrisDwKoreksiService::class)->putus(drHrd('u-arif'), $k['id'], ['keputusan' => 'SETUJU']))->status)->toBe(403);

    $t = test()->postJson('/api/v1/auth/login', ['login' => $akun['login'], 'pin' => $akun['pin']])->assertOk()->json('data.token');
    test()->withToken($t)->getJson('/api/v1/hris/dw/koreksi')->assertForbidden();
    test()->withToken($t)->postJson('/api/v1/hris/dw/koreksi/'.$k['id'].'/putus', ['keputusan' => 'SETUJU'])->assertForbidden();
    $saya = test()->withToken($t)->getJson('/api/v1/hris/me/dw-koreksi')->assertOk()->json('data');
    expect($saya)->toHaveCount(1)->and($saya[0]['id'])->toBe($k['id']);
    test()->withToken($t)->getJson('/api/v1/hris/me/dw-riwayat?bulan='.substr(drHari(-2), 0, 7))->assertOk()->assertJsonStructure(['data' => ['bulan', 'ringkasan', 'rows']]);
    test()->withToken($t)->getJson('/api/v1/hris/me/dw-upah?minggu='.drHari(-2))->assertOk()->assertJsonPath('data.status_bayar', 'BELUM');
    test()->withToken($t)->postJson('/api/v1/hris/me/dw-koreksi/'.$k['id'].'/batal')->assertOk()->assertJsonPath('data.status', 'DIBATALKAN');
    test()->withToken($t)->postJson('/api/v1/hris/me/dw-koreksi', ['ajuan_id' => $aj, 'jenis' => 'HADIR', 'alasan' => 'x'])->assertStatus(422);
});

it('answers a staff token on the DW self routes with 403 bukan_dw', function () {
    $t = hrisToken('u-arif');
    test()->withToken($t)->getJson('/api/v1/hris/me/dw-koreksi')->assertForbidden()->assertJsonPath('error.code', 'bukan_dw');
    test()->withToken($t)->getJson('/api/v1/hris/me/dw-upah')->assertForbidden();
    test()->withToken($t)->getJson('/api/v1/hris/me/dw-riwayat')->assertForbidden();
});
