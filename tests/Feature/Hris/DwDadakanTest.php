<?php

use App\Auth\OfficeAccess;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisDwDadakanService;
use App\Modules\Hris\Services\HrisDwKehadiranService;
use App\Modules\Hris\Services\HrisKeputusanService;
use App\Modules\Hris\Services\HrisUpahHarianService;
use App\Support\Modules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Dw/helpers.php';

/*
 * #427 phase 3: "DW dadakan", a Pekerja Harian who punched with no approved
 * assignment; HRD validates it later. Dates are relative to today.
 */

beforeEach(function () {
    Storage::fake('local');
    hrisSettings(['absenDw' => ['mulai' => ddHari(-10), 'divisi' => []]]);
    // HRD of the DW module = u-rizkiarfan; tarif for "Waiter"; 6 h base hours.
    $st = (object) ['tarif' => (object) ['Waiter' => 100000], 'jamDasar' => 6, 'tambahanPanjang' => 20000,
        'hr' => ['u-rizkiarfan'], 'bayarLunas' => (object) []];
    $kid = DwService::onCore() ? 'legacy_id' : 'id';
    Modules::db('dw')->update("UPDATE dw_setting SET `data` = ? WHERE `$kid` = '1'", [json_encode($st)]);
});

function ddHari(int $n): string
{
    return gmdate('Y-m-d', time() + 7 * 3600 + $n * 86400);
}

function ddMs(string $tgl, string $jam): int
{
    return (int) (CarbonImmutable::parse($tgl.' '.$jam.':00', 'Asia/Jakarta')->timestamp * 1000);
}

/** A DW with a HRIS login and face. @return array{0:string,1:array{id:string,name:string},2:array{login:string,pin:string}} */
function ddDw(string $hp, string $pool = 'dd-a'): array
{
    $id = app(DwService::class)->savePekerja(['nama' => 'Dadakan '.$hp, 'hp' => $hp, 'divisi' => 'floor',
        'posisi' => 'Waiter', 'status' => 'AKTIF'], 'HR Uji')['id'];
    $akun = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $me = ['id' => HrisDwAkun::principalId($id), 'name' => 'Dadakan '.$hp, 'pool' => $pool];
    app(HrisAttendanceService::class)->enrol($me, ['descriptor' => hrisWajahSeed($pool),
        'model' => 'sface-2021dec-int8', 'consent' => true, 'foto' => hrisFoto()]);

    return [$id, $me, ['login' => $akun['login'], 'pin' => $akun['pin']]];
}

function ddKetuk(array $me, string $arah, string $tgl, string $jam, string $alasan = 'Dipanggil mendadak'): array
{
    return app(HrisAttendanceService::class)->recordPunch($me,
        hrisWajahPunch($me['pool'], $arah, ['alasan' => $alasan]), ddMs($tgl, $jam))['punch'];
}

function ddHrd(string $uid = 'u-rizkiarfan'): array
{
    $a = app(OfficeAccess::class);

    return $a->profile($a->userById($uid));
}

function ddAjuan(string $dwId, string $tgl, string $m, string $s, bool $setuju): string
{
    $dw = app(DwService::class);
    $id = $dw->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => $m, 's' => $s, 'divisi' => 'floor', 'posisi' => 'Waiter'], 'HR Uji')['row']['id'];
    if ($setuju) {
        $dw->decideAjuan($id, 'DISETUJUI', '', 'HR Uji');
    }

    return $id;
}

function ddSenin(string $tgl): string
{
    return gmdate('Y-m-d', strtotime($tgl.' UTC') - (((int) gmdate('N', strtotime($tgl.' UTC'))) - 1) * 86400);
}

function ddBaris(array $daftar, string $dwId): ?array
{
    return collect($daftar)->firstWhere('dw_id', $dwId);
}

it('lets a DW with no assignment punch outside the divisi pilot, as a dadakan queued for HRD only', function () {
    hrisSettings(['absenDw' => ['mulai' => ddHari(-10), 'divisi' => ['bar']], 'tanpaShiftBoleh' => true]);
    [$id, $me] = ddDw('081300000001');
    [$id2, $me2] = ddDw('081300000002', 'dd-b');
    $d = ddHari(-3);
    ddAjuan($id2, $d, '08:00', '17:00', true);

    // The divisi list limits scheduled punches only.
    expect(hrisError(fn () => ddKetuk($me2, 'MASUK', $d, '08:00'))->errorCode)->toBe('absen_dw_belum_aktif');
    expect(hrisError(fn () => app(HrisAttendanceService::class)->recordPunch($me,
        hrisWajahPunch($me['pool'], 'MASUK'), ddMs($d, '09:10')))->errorCode)->toBe('validation_failed');

    $p = ddKetuk($me, 'MASUK', $d, '09:10');
    expect($p)->toMatchArray(['status' => 'MENUNGGU', 'alasan_antrean' => ['TANPA_SHIFT'], 'shift_sumber' => 'NONE']);
    $info = HrisKetukan::query()->find($p['id'])->info;
    expect($info['dadakan'])->toBeTrue()->and($info['ajuan_id'])->toBeNull();

    // Hidden from the generic HR queue and its count, shown in the dadakan one.
    $hadir = app(HrisAttendanceService::class);
    expect(collect($hadir->queue(null))->pluck('user_id')->all())->not->toContain($me['id']);
    $sebelum = $hadir->hitungQueue(null);
    expect(ddBaris(app(HrisDwDadakanService::class)->daftar(ddHrd()), $id))->not->toBeNull();

    // A scheduled punch of the other DW (outside area is not needed: late) stays in the generic queue.
    hrisSettings(['absenDw' => ['mulai' => ddHari(-10), 'divisi' => []]]);
    ddKetuk($me2, 'MASUK', $d, '20:00', 'Telat sekali');
    expect(collect($hadir->queue(null))->pluck('user_id')->all())->toContain($me2['id'])
        ->and($hadir->hitungQueue(null))->toBe($sebelum + 1);
});

it('lists dadakan groups with the punch details, usulan hours and the assignments of that day', function () {
    [$id, $me] = ddDw('081300000003');
    [$id2, $me2] = ddDw('081300000004', 'dd-b');
    $d = ddHari(-3);
    $d2 = ddHari(-2);
    ddKetuk($me, 'MASUK', $d, '09:10');
    ddKetuk($me, 'PULANG', $d, '15:40', 'Pulang dadakan');
    ddKetuk($me2, 'MASUK', $d2, '20:20');
    $menunggu = ddAjuan($id2, $d2, '01:00', '02:00', false);

    $svc = app(HrisDwDadakanService::class);
    $daftar = $svc->daftar(ddHrd());
    $a = ddBaris($daftar, $id);
    expect($a)->toMatchArray(['key' => $id.'|'.$d, 'nama' => 'Dadakan 081300000003', 'hp' => '081300000003', 'tgl' => $d,
        'alasan' => 'Dipanggil mendadak', 'lupa_pulang' => false, 'status' => 'MENUNGGU', 'ajuan_id' => null,
        'ajuan_hari_itu' => [], 'usulan' => ['mulai' => '09:00', 'selesai' => '16:00']])
        ->and($a['masuk'])->toMatchArray(['jam' => '09:10', 'status' => 'MENUNGGU', 'dalam_area' => true, 'jarak_m' => null])
        ->and($a['masuk']['id'])->toBeString()
        ->and($a['pulang']['jam'])->toBe('15:40');

    $b = ddBaris($daftar, $id2);
    expect($b['pulang'])->toBeNull()
        ->and($b['lupa_pulang'])->toBeTrue()
        ->and($b['usulan'])->toBe(['mulai' => '20:00', 'selesai' => '02:00'])
        ->and($b['ajuan_hari_itu'])->toBe([['id' => $menunggu, 'mulai' => '01:00', 'selesai' => '02:00', 'divisi' => 'floor',
            'posisi' => 'Waiter', 'status' => 'MENUNGGU', 'hadir' => '']]);
    expect(array_column($daftar, 'tgl'))->toBe([$d, $d2]);

    // Range filter, and SEMUA vs MENUNGGU once one is rejected.
    expect($svc->daftar(ddHrd(), 'MENUNGGU', $d2, $d2))->toHaveCount(1);
    $svc->tolak(ddHrd(), $id2, $d2, 'Tidak dikenal');
    expect($svc->daftar(ddHrd()))->toHaveCount(1)
        ->and(ddBaris($svc->daftar(ddHrd(), 'SEMUA'), $id2)['status'])->toBe('DITOLAK');
});

it('validates a dadakan into a new approved assignment: linked, VALID, HADIR and paid', function () {
    [$id, $me] = ddDw('081300000005');
    $d = ddHari(-3);
    $m = ddKetuk($me, 'MASUK', $d, '09:10');
    $o = ddKetuk($me, 'PULANG', $d, '15:40', 'Pulang dadakan');
    $svc = app(HrisDwDadakanService::class);

    $out = $svc->sahkan(ddHrd(), ['dw_id' => $id, 'tgl' => $d, 'divisi' => 'floor', 'posisi' => 'Waiter', 'mulai' => '09:00', 'selesai' => '16:00']);
    expect($out)->toMatchArray(['key' => $id.'|'.$d, 'baru' => true, 'hadir' => 'HADIR'])->and($out['ketukan'])->toHaveCount(2);
    $aj = app(DwService::class)->ajuanById($out['ajuan_id']);
    expect($aj)->toMatchArray(['status' => 'DISETUJUI', 'catatan' => 'Dadakan, disahkan dari absen', 'hadir' => 'HADIR',
        'hadir_oleh' => 'ABSEN', 'hadir_nota' => 'Dadakan · Masuk 09:10', 'putus_oleh' => ddHrd()['name']]);

    foreach ([$m['id'], $o['id']] as $kid) {
        $k = HrisKetukan::query()->find($kid);
        expect($k->status)->toBe('VALID')->and($k->info['ajuan_id'])->toBe($out['ajuan_id'])->and($k->info['dadakan'])->toBeTrue()
            ->and($k->diputus_oleh)->toBe(ddHrd()['name'])->and((int) $k->diputus_at)->toBeGreaterThan(0);
    }
    $baris = ddBaris($svc->daftar(ddHrd(), 'SEMUA'), $id);
    expect($baris)->toMatchArray(['status' => 'DISAHKAN', 'ajuan_id' => $out['ajuan_id']]);
    expect($svc->daftar(ddHrd()))->toBe([]);
    expect(collect(app(HrisAttendanceService::class)->queue(null))->pluck('user_id')->all())->not->toContain($me['id']);

    // Pay: tarif 100000 + 20000 for the 7 hour shift.
    $minggu = app(HrisUpahHarianService::class)->minggu(ddHrd(), ddSenin($d));
    $orang = collect($minggu['tujuan'])->flatMap(fn ($t) => $t['orang'])->firstWhere('dw_id', $id);
    expect($orang['total'])->toBe(120000)->and($orang['rincian'][0])->toMatchArray(['id' => $out['ajuan_id'], 'hadir' => 'HADIR', 'upah' => 120000]);

    // Retried: 409, and the ALFA job leaves the assignment alone.
    expect(hrisError(fn () => $svc->sahkan(ddHrd(), ['dw_id' => $id, 'tgl' => $d, 'ajuan_id' => $out['ajuan_id']]))->errorCode)->toBe('sudah_disahkan');
    app(HrisDwKehadiranService::class)->proses();
    expect(app(DwService::class)->ajuanById($out['ajuan_id'])['hadir'])->toBe('HADIR');
    expect(app(DwService::class)->listAssignments(['dwId' => $id, 'status' => ['DISETUJUI', 'MENUNGGU']]))->toHaveCount(1);
});

it('links a dadakan to an existing waiting assignment and approves it', function () {
    [$id, $me] = ddDw('081300000006');
    $d = ddHari(-3);
    $aj = ddAjuan($id, $d, '09:00', '15:00', false);
    ddKetuk($me, 'MASUK', $d, '09:05');
    $out = app(HrisDwDadakanService::class)->sahkan(ddHrd(), ['dw_id' => $id, 'tgl' => $d, 'ajuan_id' => $aj]);
    expect($out)->toMatchArray(['ajuan_id' => $aj, 'baru' => false]);
    expect(app(DwService::class)->ajuanById($aj))->toMatchArray(['status' => 'DISETUJUI', 'hadir' => 'HADIR', 'hadir_oleh' => 'ABSEN']);

    // An assignment of another day or another DW is refused.
    [$id2, $me2] = ddDw('081300000007', 'dd-b');
    ddKetuk($me2, 'MASUK', $d, '09:05');
    $e = hrisError(fn () => app(HrisDwDadakanService::class)->sahkan(ddHrd(), ['dw_id' => $id2, 'tgl' => $d, 'ajuan_id' => $aj]));
    expect($e->status)->toBe(422);
});

it('answers 422 with the DW rule message when the shift clashes, and changes nothing', function () {
    [$id, $me] = ddDw('081300000008');
    $d = ddHari(-3);
    $m = ddKetuk($me, 'MASUK', $d, '09:10');
    ddAjuan($id, $d, '08:00', '12:00', false);

    $e = hrisError(fn () => app(HrisDwDadakanService::class)->sahkan(ddHrd(),
        ['dw_id' => $id, 'tgl' => $d, 'divisi' => 'floor', 'posisi' => 'Waiter', 'mulai' => '09:00', 'selesai' => '14:00']));
    expect($e->errorCode)->toBe('overlap')->and($e->status)->toBe(422)->and($e->getMessage())->toBe('Shift bertindih dengan jadwal yang sudah ada.');
    expect(HrisKetukan::query()->find($m['id'])->status)->toBe('MENUNGGU');
    expect(app(DwService::class)->listAssignments(['dwId' => $id, 'status' => ['DISETUJUI']]))->toBe([]);

    $e = hrisError(fn () => app(HrisDwDadakanService::class)->sahkan(ddHrd(),
        ['dw_id' => 'DW-TIDAK-ADA', 'tgl' => $d, 'divisi' => 'floor', 'posisi' => 'Waiter', 'mulai' => '09:00', 'selesai' => '14:00']));
    expect($e->errorCode)->toBe('not_found')->and($e->status)->toBe(404);
});

it('rejects a dadakan: punches DITOLAK, no assignment, nothing paid, and it cannot be validated afterwards', function () {
    [$id, $me] = ddDw('081300000009');
    $d = ddHari(-3);
    $m = ddKetuk($me, 'MASUK', $d, '09:10');
    $svc = app(HrisDwDadakanService::class);

    expect(hrisError(fn () => $svc->tolak(ddHrd(), $id, $d, '  '))->errorCode)->toBe('validation_failed');
    $out = $svc->tolak(ddHrd(), $id, $d, 'Tidak ada permintaan');
    expect($out['status'])->toBe('DITOLAK');
    $k = HrisKetukan::query()->find($m['id']);
    expect($k->status)->toBe('DITOLAK')->and($k->nota)->toBe('Tidak ada permintaan')->and($k->diputus_oleh)->toBe(ddHrd()['name']);
    expect(app(DwService::class)->listAssignments(['dwId' => $id, 'status' => ['MENUNGGU', 'DISETUJUI', 'DITOLAK']]))->toBe([]);
    $minggu = app(HrisUpahHarianService::class)->minggu(ddHrd(), ddSenin($d));
    expect(collect($minggu['tujuan'])->flatMap(fn ($t) => $t['orang'])->firstWhere('dw_id', $id))->toBeNull();

    expect(hrisError(fn () => $svc->tolak(ddHrd(), $id, $d, 'lagi'))->errorCode)->toBe('sudah_ditolak');
    expect(hrisError(fn () => $svc->sahkan(ddHrd(), ['dw_id' => $id, 'tgl' => $d, 'divisi' => 'floor', 'posisi' => 'Waiter',
        'mulai' => '09:00', 'selesai' => '15:00']))->errorCode)->toBe('sudah_ditolak');
    expect(hrisError(fn () => $svc->tolak(ddHrd(), $id, ddHari(-5), 'x'))->status)->toBe(404);
});

it('counts waiting dadakan in the Kotak keputusan for HRD only', function () {
    Http::fake();
    [$id, $me] = ddDw('081300000010');
    ddKetuk($me, 'MASUK', ddHari(-3), '09:10');
    $kp = app(HrisKeputusanService::class);
    expect($kp->jumlah(ddHrd())['dw_dadakan'])->toBe(1)
        ->and($kp->jumlah(ddHrd('u-arif'))['dw_dadakan'])->toBe(0);
    app(HrisDwDadakanService::class)->tolak(ddHrd(), $id, ddHari(-3), 'x');
    expect($kp->jumlah(ddHrd())['dw_dadakan'])->toBe(0);
});

it('serves the HRD endpoints over HTTP', function () {
    [$id, $me] = ddDw('081300000011');
    $d = ddHari(-3);
    ddKetuk($me, 'MASUK', $d, '09:10');
    $t = hrisToken('u-rizkiarfan');

    $l = test()->withToken($t)->getJson('/api/v1/hris/dw/dadakan')->assertOk()->json('data');
    expect(ddBaris($l, $id)['key'])->toBe($id.'|'.$d);
    test()->withToken($t)->getJson('/api/v1/hris/dw/dadakan?status=LAIN')->assertStatus(422);
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/sahkan', ['dw_id' => $id, 'tgl' => $d])->assertStatus(422);
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/tolak', ['dw_id' => $id, 'tgl' => $d])->assertStatus(422);
    $r = test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/sahkan', ['dw_id' => $id, 'tgl' => $d, 'divisi' => 'floor',
        'posisi' => 'Waiter', 'mulai' => '09:00', 'selesai' => '15:00', 'catatan' => 'Uji'])->assertOk()->json('data');
    expect($r['baru'])->toBeTrue();
    expect(app(DwService::class)->ajuanById($r['ajuan_id'])['catatan'])->toBe('Uji');
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/sahkan', ['dw_id' => $id, 'tgl' => $d, 'ajuan_id' => $r['ajuan_id']])
        ->assertStatus(409)->assertJsonPath('error.code', 'sudah_disahkan');
});

it('refuses a head and a non-HRD with 403', function () {
    [$id, $me] = ddDw('081300000012');
    ddKetuk($me, 'MASUK', ddHari(-3), '09:10');
    $t = hrisToken('u-arif');
    test()->withToken($t)->getJson('/api/v1/hris/dw/dadakan')->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/sahkan', [])->assertStatus(403);
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/tolak', [])->assertStatus(403);
});

it('refuses a DW token on every HRD endpoint', function () {
    [$id, $me, $akun] = ddDw('081300000013');
    $t = test()->postJson('/api/v1/auth/login', $akun)->assertOk()->json('data.token');
    test()->withToken($t)->getJson('/api/v1/hris/dw/dadakan')->assertStatus(403)->assertJsonPath('error.code', 'dw_tidak_berhak');
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/sahkan', ['dw_id' => $id])->assertStatus(403)->assertJsonPath('error.code', 'dw_tidak_berhak');
    test()->withToken($t)->postJson('/api/v1/hris/dw/dadakan/tolak', ['dw_id' => $id])->assertStatus(403)->assertJsonPath('error.code', 'dw_tidak_berhak');
});

it('shows the DW their own dadakan and its status on me/dw-jadwal and me/today', function () {
    [$id, $me, $akun] = ddDw('081300000014');
    $d1 = ddHari(-3);
    $d2 = ddHari(-2);
    $d3 = ddHari(-20);
    ddKetuk($me, 'MASUK', $d1, '09:10', 'Dipanggil Pak Budi');
    ddKetuk($me, 'PULANG', $d1, '15:40', 'Pulang dadakan');
    ddKetuk($me, 'MASUK', $d2, '10:00', 'Dipanggil lagi');
    app(HrisDwDadakanService::class)->tolak(ddHrd(), $id, $d2, 'Tidak ada permintaan');
    $t = test()->postJson('/api/v1/auth/login', $akun)->assertOk()->json('data.token');

    $j = test()->withToken($t)->getJson('/api/v1/hris/me/dw-jadwal')->assertOk()->json('data');
    expect($j['dadakan'])->toBe([
        ['tgl' => $d2, 'masuk' => '10:00', 'pulang' => null, 'status' => 'DITOLAK', 'catatan' => 'Tidak ada permintaan'],
        ['tgl' => $d1, 'masuk' => '09:10', 'pulang' => '15:40', 'status' => 'MENUNGGU', 'catatan' => 'Dipanggil Pak Budi'],
    ]);

    app(HrisDwDadakanService::class)->sahkan(ddHrd(), ['dw_id' => $id, 'tgl' => $d1, 'divisi' => 'floor', 'posisi' => 'Waiter', 'mulai' => '09:00', 'selesai' => '16:00']);
    $h = test()->withToken($t)->getJson('/api/v1/hris/me/today')->assertOk()->json('data');
    expect(collect($h['dadakan'])->firstWhere('tgl', $d1)['status'])->toBe('DISAHKAN')
        ->and(collect($h['dadakan'])->pluck('tgl')->all())->not->toContain($d3);
});

it('keeps the punch open on screen for a DW with no assignment while the divisi pilot is on', function () {
    hrisSettings(['absenDw' => ['mulai' => ddHari(-10), 'divisi' => ['bar']]]);
    [$id, , $akun] = ddDw('081300000015');
    $t = test()->postJson('/api/v1/auth/login', $akun)->assertOk()->json('data.token');

    foreach (['me/today', 'me/dw-jadwal'] as $jalur) {
        test()->withToken($t)->getJson('/api/v1/hris/'.$jalur)->assertOk()
            ->assertJsonPath('data.absen_dw.aktif', true)->assertJsonPath('data.absen_dw.alasan', '');
    }

    // With an assignment of a divisi outside the pilot it stays closed.
    ddAjuan($id, ddHari(0), '00:00', '23:59', true);
    test()->withToken($t)->getJson('/api/v1/hris/me/today')->assertOk()
        ->assertJsonPath('data.absen_dw.aktif', false)->assertJsonPath('data.absen_dw.alasan', 'divisi');
});

it('lets a DW clock out when HRD adds the assignment after the dadakan MASUK', function () {
    [$id, $me] = ddDw('081300000016');
    $d = ddHari(-3);
    ddKetuk($me, 'MASUK', $d, '09:10');
    $aj = ddAjuan($id, $d, '09:00', '16:00', true);

    expect(ddKetuk($me, 'PULANG', $d, '16:05'))->toMatchArray(['status' => 'MENUNGGU', 'tanggal_kerja' => $d]);
    $b = ddBaris(app(HrisDwDadakanService::class)->daftar(ddHrd()), $id);
    expect($b['masuk']['jam'])->toBe('09:10')->and($b['pulang']['jam'])->toBe('16:05')
        ->and(array_column($b['ajuan_hari_itu'], 'id'))->toBe([$aj]);
});

it('keeps last night\'s dadakan open on screen until 06:00, not after', function () {
    [, $me] = ddDw('081300000017');
    $d = ddHari(-3);
    $besok = ddHari(-2);
    ddKetuk($me, 'MASUK', $d, '19:00');
    $layar = new ReflectionMethod(HrisAttendanceService::class, 'jadwalLayar');
    $hadir = app(HrisAttendanceService::class);

    expect($layar->invoke($hadir, $me['id'], ddMs($besok, '01:30'))[0])->toBe($d)
        ->and($layar->invoke($hadir, $me['id'], ddMs($besok, '07:00'))[0])->toBe($besok);

    ddKetuk($me, 'PULANG', $besok, '01:35');
    expect($layar->invoke($hadir, $me['id'], ddMs($besok, '01:40'))[0])->toBe($besok);
});
