<?php

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisWajah;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisDwKehadiranService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\PunchRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Dw/helpers.php';

/*
 * #427 phase 2: a Pekerja Harian (DW) punches on their own phone. Dates are
 * relative to today so the no-show job (14 day look-back) keeps working.
 */

beforeEach(fn () => Storage::fake('local'));

function absenHari(int $n): string
{
    return gmdate('Y-m-d', time() + 7 * 3600 + $n * 86400);
}

/** Epoch ms of "HH:MM" WIB on a Y-m-d date. */
function absenMs(string $tgl, string $jam): int
{
    return (int) (CarbonImmutable::parse($tgl.' '.$jam.':00', 'Asia/Jakarta')->timestamp * 1000);
}

function absenNyalakan(array $divisi = [], ?string $mulai = null): void
{
    hrisSettings(['absenDw' => ['mulai' => $mulai ?? absenHari(-6), 'divisi' => $divisi]]);
}

/** A DW with a HRIS login and an enrolled face. @return array{0:string,1:array{id:string,name:string}} */
function absenDw(string $hp, bool $wajah = true, string $divisi = 'floor'): array
{
    $id = app(DwService::class)->savePekerja(['nama' => 'Absen '.$hp, 'hp' => $hp, 'divisi' => $divisi,
        'posisi' => 'Waiter', 'status' => 'AKTIF'], 'HR Uji')['id'];
    app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $me = ['id' => HrisDwAkun::principalId($id), 'name' => 'Absen '.$hp];
    if ($wajah) {
        app(HrisAttendanceService::class)->enrol($me, ['descriptor' => hrisWajahSeed('dw-pool'),
            'model' => 'sface-2021dec-int8', 'consent' => true, 'foto' => hrisFoto()]);
    }

    return [$id, $me];
}

/** An approved assignment; returns its id. */
function absenAjuan(string $dwId, string $tgl, string $m = '08:00', string $s = '17:00', string $divisi = 'floor', bool $setuju = true): string
{
    $dw = app(DwService::class);
    $id = $dw->saveAjuan(['dwId' => $dwId, 'tgl' => $tgl, 'm' => $m, 's' => $s, 'divisi' => $divisi, 'posisi' => 'Waiter'], 'HR Uji')['row']['id'];
    if ($setuju) {
        $dw->decideAjuan($id, 'DISETUJUI', '', 'HR Uji');
    }

    return $id;
}

function absenKetuk(array $me, string $arah, string $tgl, string $jam, array $extra = []): array
{
    return app(HrisAttendanceService::class)->recordPunch($me,
        hrisWajahPunch('dw-pool', $arah, $extra), absenMs($tgl, $jam));
}

function absenAjuanRow(string $id): array
{
    return app(DwService::class)->ajuanById($id);
}

it('refuses while the switch is off, before mulai, and outside the listed divisi', function () {
    [$id, $me] = absenDw('081200001001');
    $d = absenHari(-3);
    absenAjuan($id, $d);

    hrisSettings(['absenDw' => ['mulai' => '', 'divisi' => []]]);
    expect(hrisError(fn () => absenKetuk($me, 'MASUK', $d, '08:00'))->errorCode)->toBe('absen_dw_belum_aktif');

    absenNyalakan([], absenHari(1));
    $e = hrisError(fn () => absenKetuk($me, 'MASUK', $d, '08:00'));
    expect($e->errorCode)->toBe('absen_dw_belum_aktif')->and($e->status)->toBe(403);

    absenNyalakan(['bar']);
    $e = hrisError(fn () => absenKetuk($me, 'MASUK', $d, '08:00'));
    expect($e->errorCode)->toBe('absen_dw_belum_aktif')->and($e->getMessage())->toContain('divisi');
    expect(HrisKetukan::query()->where('user_id', $me['id'])->count())->toBe(0);

    absenNyalakan(['Bar', 'FLOOR']);
    expect(absenKetuk($me, 'MASUK', $d, '08:00')['punch']['status'])->toBe('VALID');
});

it('sets HADIR on a valid MASUK, stores the assignment in info and the divisi on the row', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001002');
    $d = absenHari(-3);
    $aj = absenAjuan($id, $d);

    $p = absenKetuk($me, 'MASUK', $d, '07:55')['punch'];
    expect($p)->toMatchArray(['status' => 'VALID', 'shift_sumber' => 'DW', 'shift_kode' => 'Waiter',
        'shift_mulai' => '08:00', 'shift_selesai' => '17:00', 'divisi' => 'floor', 'nama' => 'Absen 081200001002',
        'telat_menit' => 0, 'tanggal_kerja' => $d]);
    expect(HrisKetukan::query()->find($p['id'])->info['ajuan_id'])->toBe($aj);
    $r = absenAjuanRow($aj);
    expect($r)->toMatchArray(['hadir' => 'HADIR', 'hadir_oleh' => 'ABSEN', 'hadir_nota' => 'Masuk 07:55'])
        ->and((int) $r['hadir_at'])->toBeGreaterThan(0);
});

it('sets TELAT when the punch is late by the staff rule', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001003');
    $d = absenHari(-3);
    $aj = absenAjuan($id, $d);
    $p = absenKetuk($me, 'MASUK', $d, '08:10')['punch'];
    expect($p['status'])->toBe('VALID')->and($p['telat_menit'])->toBe(5);
    expect(absenAjuanRow($aj))->toMatchArray(['hadir' => 'TELAT', 'hadir_oleh' => 'ABSEN', 'hadir_nota' => 'Masuk 08:10']);
});

it('keeps a manual value and lets a late punch fix a system ALFA', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001005');
    $d1 = absenHari(-4);
    $d2 = absenHari(-3);
    $manual = absenAjuan($id, $d1);
    $otomatis = absenAjuan($id, $d2);
    app(DwService::class)->saveHadir($manual, 'ALFA', 'Dicek HRD', 'HRD Uji');
    app(DwService::class)->setHadirOtomatis($otomatis, 'ALFA', 'Tidak absen masuk', true);

    absenKetuk($me, 'MASUK', $d1, '08:00');
    expect(absenAjuanRow($manual))->toMatchArray(['hadir' => 'ALFA', 'hadir_oleh' => 'HRD Uji', 'hadir_nota' => 'Dicek HRD']);

    absenKetuk($me, 'MASUK', $d2, '08:00');
    expect(absenAjuanRow($otomatis))->toMatchArray(['hadir' => 'HADIR', 'hadir_oleh' => 'ABSEN']);
});

it('follows the no-shift path for a DW without an assignment: TANPA_SHIFT needs a reason and touches nothing', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001006');
    $d = absenHari(-3);
    $lain = absenAjuan($id, absenHari(-2));

    $e = hrisError(fn () => absenKetuk($me, 'MASUK', $d, '09:00'));
    expect($e->errorCode)->toBe('validation_failed');
    $p = absenKetuk($me, 'MASUK', $d, '09:00', ['alasan' => 'Dipanggil mendadak'])['punch'];
    expect($p)->toMatchArray(['status' => 'MENUNGGU', 'alasan_antrean' => ['TANPA_SHIFT'], 'shift_sumber' => 'NONE']);
    expect(absenAjuanRow($lain)['hadir'])->toBe('');
});

it('picks the right assignment when a DW has two on one day, one MASUK/PULANG pair each', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001007');
    $d = absenHari(-3);
    $pagi = absenAjuan($id, $d, '08:00', '12:00');
    $malam = absenAjuan($id, $d, '18:00', '23:00');

    $p1 = absenKetuk($me, 'MASUK', $d, '08:00')['punch'];
    expect($p1)->toMatchArray(['shift_mulai' => '08:00', 'blok' => 1, 'status' => 'VALID']);
    $o1 = absenKetuk($me, 'PULANG', $d, '12:05')['punch'];
    expect($o1)->toMatchArray(['arah' => 'PULANG', 'blok' => 1, 'status' => 'VALID', 'shift_mulai' => '08:00']);
    $p2 = absenKetuk($me, 'MASUK', $d, '17:55')['punch'];
    expect($p2)->toMatchArray(['shift_mulai' => '18:00', 'shift_selesai' => '23:00', 'blok' => 2, 'status' => 'VALID']);
    expect(absenAjuanRow($pagi)['hadir'])->toBe('HADIR')->and(absenAjuanRow($malam)['hadir'])->toBe('HADIR');
    $o2 = absenKetuk($me, 'PULANG', $d, '23:02')['punch'];
    expect($o2)->toMatchArray(['blok' => 2, 'shift_mulai' => '18:00', 'status' => 'VALID']);

    $info = HrisKetukan::query()->where('user_id', $me['id'])->orderBy('waktu')->get()->map(fn ($k) => $k->arah.$k->blok.':'.$k->info['ajuan_id'])->all();
    expect($info)->toBe(['MASUK1:'.$pagi, 'PULANG1:'.$pagi, 'MASUK2:'.$malam, 'PULANG2:'.$malam]);
});

it('accepts a PULANG after midnight for an overnight assignment, on the MASUK date', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001008');
    $d = absenHari(-3);
    $besok = absenHari(-2);
    $aj = absenAjuan($id, $d, '22:00', '02:00');

    $m = absenKetuk($me, 'MASUK', $d, '21:58')['punch'];
    expect($m)->toMatchArray(['status' => 'VALID', 'lintas_hari' => true, 'tanggal_kerja' => $d]);
    $o = absenKetuk($me, 'PULANG', $besok, '02:05')['punch'];
    expect($o)->toMatchArray(['arah' => 'PULANG', 'status' => 'VALID', 'tanggal_kerja' => $d, 'shift_mulai' => '22:00']);
    expect(HrisKetukan::query()->find($o['id'])->info['ajuan_id'])->toBe($aj);
    expect(absenAjuanRow($aj)['hadir'])->toBe('HADIR');
});

it('picks the overnight assignment of yesterday for a MASUK after midnight', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001009');
    $d = absenHari(-3);
    $besok = absenHari(-2);
    $aj = absenAjuan($id, $d, '22:00', '02:00');
    $p = absenKetuk($me, 'MASUK', $besok, '00:30')['punch'];
    expect($p)->toMatchArray(['status' => 'VALID', 'tanggal_kerja' => $d]);
    expect(HrisKetukan::query()->find($p['id'])->info['ajuan_id'])->toBe($aj);
});

it('does not lock the next MASUK behind a forgotten clock-out', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001010');
    $d1 = absenHari(-4);
    $d2 = absenHari(-3);
    absenAjuan($id, $d1);
    absenAjuan($id, $d2);
    absenKetuk($me, 'MASUK', $d1, '08:00');
    // no PULANG on d1
    $p = absenKetuk($me, 'MASUK', $d2, '08:00')['punch'];
    expect($p['status'])->toBe('VALID');
    $today = app(HrisAttendanceService::class)->meToday($me);
    expect($today['sisaKemarin'])->toBeNull();
});

it('sets the kehadiran when HR approves a queued MASUK', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001011');
    $d = absenHari(-3);
    $aj = absenAjuan($id, $d, '08:00', '12:00');
    $p = absenKetuk($me, 'MASUK', $d, '12:30', ['alasan' => 'Macet'])['punch'];
    expect($p)->toMatchArray(['status' => 'MENUNGGU', 'alasan_antrean' => ['LUAR_SHIFT']]);
    expect(absenAjuanRow($aj)['hadir'])->toBe('');

    $out = app(HrisAttendanceService::class)->decide($p['id'], 'VALID', 'ok', 'HRD Uji', $p['berubah']);
    expect($out['ok'])->toBeTrue();
    expect(absenAjuanRow($aj))->toMatchArray(['hadir' => 'TELAT', 'hadir_oleh' => 'ABSEN']);
});

it('marks ALFA for a no-show, flags a forgotten clock-out, and is idempotent', function () {
    absenNyalakan();
    [$a, $meA] = absenDw('081200001012');           // punched in, never out
    [$b] = absenDw('081200001013', false);           // never came
    [$c] = absenDw('081200001014', false);           // manual value
    [$e] = absenDw('081200001015', false);           // manual reset to "belum"
    [$f] = absenDw('081200001016', false, 'bar');    // divisi not in the list
    $g = app(DwService::class)->savePekerja(['nama' => 'Tanpa Akun', 'hp' => '081200001017', 'divisi' => 'floor', 'posisi' => 'Waiter', 'status' => 'AKTIF'], 'HR Uji')['id'];
    absenNyalakan(['floor']);
    $d = absenHari(-2);
    $lama = absenHari(-9);          // before mulai (-6)
    $ajA = absenAjuan($a, $d);
    $ajB = absenAjuan($b, $d);
    $ajC = absenAjuan($c, $d);
    $ajE = absenAjuan($e, $d);
    $ajF = absenAjuan($f, $d, '08:00', '17:00', 'bar');
    $ajG = absenAjuan($g, $d);
    $ajLama = absenAjuan($b, $lama);
    $ajBelum = absenAjuan($b, absenHari(0), '23:00', '23:59');   // its end has not passed
    app(DwService::class)->saveHadir($ajC, 'HADIR', 'Dicek HRD', 'HRD Uji');
    app(DwService::class)->saveHadir($ajE, '', '', 'HRD Uji');
    absenKetuk($meA, 'MASUK', $d, '08:00');

    $svc = app(HrisDwKehadiranService::class);
    $cek = $svc->proses(true);
    expect(array_column($cek['alfa'], 'ajuan_id'))->toBe([$ajB])->and(array_column($cek['lupa_pulang'], 'ajuan_id'))->toBe([$ajA]);
    expect(absenAjuanRow($ajB)['hadir'])->toBe('')
        ->and(HrisKetukan::query()->where('user_id', $meA['id'])->first()->info['lupa_pulang'] ?? false)->toBeFalse();

    expect(Artisan::call('hris:dw-kehadiran'))->toBe(0);
    expect(absenAjuanRow($ajB))->toMatchArray(['hadir' => 'ALFA', 'hadir_oleh' => 'ABSEN', 'hadir_nota' => 'Tidak absen masuk']);
    expect(absenAjuanRow($ajA)['hadir'])->toBe('HADIR')
        ->and(HrisKetukan::query()->where('user_id', $meA['id'])->first()->info['lupa_pulang'])->toBeTrue();
    foreach ([$ajLama, $ajBelum, $ajF, $ajG, $ajE] as $untouched) {
        expect(absenAjuanRow($untouched)['hadir'])->toBe('');
    }
    expect(absenAjuanRow($ajC))->toMatchArray(['hadir' => 'HADIR', 'hadir_oleh' => 'HRD Uji']);

    $at = absenAjuanRow($ajB)['hadir_at'];
    $lagi = $svc->proses(false);
    expect($lagi['alfa'])->toBe([])->and($lagi['lupa_pulang'])->toBe([])
        ->and(absenAjuanRow($ajB)['hadir_at'])->toBe($at);
});

it('does nothing while the switch is off', function () {
    hrisSettings(['absenDw' => ['mulai' => '', 'divisi' => []]]);
    [$id] = absenDw('081200001018', false);
    $aj = absenAjuan($id, absenHari(-2));
    $out = app(HrisDwKehadiranService::class)->proses(false);
    expect($out['aktif'])->toBeFalse()->and(absenAjuanRow($aj)['hadir'])->toBe('');
    expect(Artisan::call('hris:dw-kehadiran'))->toBe(0);
});

it('exposes hadir_sumber and absen on assignments with ONE punch query for the list', function () {
    absenNyalakan();
    [$a, $meA] = absenDw('081200001019');
    [$b] = absenDw('081200001020', false);
    $d = absenHari(-2);
    $ajA = absenAjuan($a, $d);
    $ajB = absenAjuan($b, $d);
    $ajC = absenAjuan($b, absenHari(-1));
    app(DwService::class)->saveHadir($ajC, 'HADIR', '', 'HRD Uji');
    absenKetuk($meA, 'MASUK', $d, '08:10');
    absenKetuk($meA, 'PULANG', $d, '17:01');

    $rows = app(DwService::class)->listAssignments(['status' => ['DISETUJUI'], 'dari' => $d, 'sampai' => absenHari(-1)]);
    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = $q->sql;
    });
    $out = collect(app(HrisDwKehadiranService::class)->perkaya($rows))->keyBy('id');
    expect(count(array_filter($sql, fn ($s) => str_contains($s, 'hris_ketukan'))))->toBe(1);

    expect($out[$ajA]['hadir_sumber'])->toBe('ABSEN')
        ->and($out[$ajA]['absen'])->toBe(['masuk' => '08:10', 'pulang' => '17:01', 'lupa_pulang' => false, 'masuk_status' => 'VALID'])
        ->and($out[$ajB]['hadir_sumber'])->toBe('')->and($out[$ajB]['absen'])->toBeNull()
        ->and($out[$ajC]['hadir_sumber'])->toBe('MANUAL')
        ->and($out[$ajA])->toHaveKeys(['hadir', 'hadirNota', 'hadirOleh', 'hadirAt']);

    // v1 HTTP: assignments, one assignment and overview carry the new keys; legacy stays as it was.
    $t = loginAs(officeUser('u-rizkiarfan'));
    $lst = test()->withToken($t)->getJson('/api/v1/dw/assignments?status=DISETUJUI&from='.$d.'&to='.absenHari(-1))->assertOk()->json('data');
    expect(collect($lst)->firstWhere('id', $ajA))->toHaveKeys(['hadir_sumber', 'absen']);
});

it('serves the DW assignment with absen on the single and overview reads over HTTP', function () {
    absenNyalakan();
    [$a, $meA] = absenDw('081200001021');
    $d = absenHari(-1);
    $aj = absenAjuan($a, $d);
    absenKetuk($meA, 'MASUK', $d, '08:00');
    $t = loginAs(officeUser('u-rizkiarfan'));
    $one = test()->withToken($t)->getJson('/api/v1/dw/assignments/'.$aj)->assertOk()->json('data');
    expect($one['hadir_sumber'])->toBe('ABSEN')->and($one['absen']['masuk'])->toBe('08:00')->and($one['absen']['pulang'])->toBeNull();
    $ov = test()->withToken($t)->getJson('/api/v1/dw/overview?from='.$d.'&to='.$d)->assertOk()->json('data.ajuan');
    expect(collect($ov)->firstWhere('id', $aj))->toHaveKeys(['hadir_sumber', 'absen']);
});

it('stores, validates and defaults the absenDw setting through the HR endpoint', function () {
    hrisMakeHr('u-dwipa');
    $t = hrisToken('u-dwipa');
    expect(test()->withToken($t)->getJson('/api/v1/hris/settings')->assertOk()->json('data.absenDw'))
        ->toBe(['mulai' => '', 'divisi' => []]);
    test()->withToken($t)->putJson('/api/v1/hris/settings', ['data' => ['absenDw' => ['mulai' => 'besok', 'divisi' => []]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    test()->withToken($t)->putJson('/api/v1/hris/settings', ['data' => ['absenDw' => ['mulai' => '2026-11-20', 'divisi' => [1]]]])
        ->assertStatus(422);
    test()->withToken($t)->putJson('/api/v1/hris/settings', ['data' => ['absenDw' => ['mulai' => '2026-11-20', 'divisi' => ['floor', 'bar', 'floor']]]])
        ->assertOk()->assertJsonPath('data.absenDw', ['mulai' => '2026-11-20', 'divisi' => ['floor', 'bar']]);
});

it('gives the DW the shift, the assignments with absen and the switch state on me/today and me/dw-jadwal', function () {
    absenNyalakan();
    $id = app(DwService::class)->savePekerja(['nama' => 'Layar Uji', 'hp' => '081200001022', 'divisi' => 'floor',
        'posisi' => 'Waiter', 'status' => 'AKTIF'], 'HR Uji')['id'];
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $hari = hrisToday();
    $aj = absenAjuan($id, $hari, '00:00', '23:59');
    $kemarin = absenAjuan($id, absenHari(-1));
    app(DwService::class)->saveHadir($kemarin, 'ALFA', 'x', 'HRD Uji');
    $t = test()->postJson('/api/v1/auth/login', ['login' => $r['login'], 'pin' => $r['pin']])->assertOk()->json('data.token');

    $today = test()->withToken($t)->getJson('/api/v1/hris/me/today')->assertOk()->json('data');
    expect($today['jenis'])->toBe('DW')
        ->and($today['shift'])->toMatchArray(['sumber' => 'DW', 'kode' => 'Waiter', 'mulai' => '00:00', 'selesai' => '23:59', 'ajuan_id' => $aj])
        ->and($today['absen_dw'])->toMatchArray(['aktif' => true, 'alasan' => ''])
        ->and($today['ajuan_hari_ini'])->toHaveCount(1)
        ->and($today['ajuan_hari_ini'][0])->toMatchArray(['id' => $aj, 'hadir' => '', 'hadir_sumber' => '', 'absen' => null]);

    $j = test()->withToken($t)->getJson('/api/v1/hris/me/dw-jadwal')->assertOk()->json('data');
    $baris = collect($j['rows'])->keyBy('id');
    expect($j['shift'])->toMatchArray(['sumber' => 'DW', 'ajuan_id' => $aj])
        ->and($j['absen_dw']['aktif'])->toBeTrue()
        ->and($baris[$kemarin])->toMatchArray(['hadir' => 'ALFA', 'hadir_nota' => 'x', 'hadir_sumber' => 'MANUAL', 'absen' => null])
        ->and($baris[$aj])->toHaveKeys(['hadir', 'hadir_nota', 'hadir_sumber', 'absen']);

    // Off again (services resolved afresh: a route keeps its controller, and its memoized settings, across requests in one test).
    hrisSettings(['absenDw' => ['mulai' => '', 'divisi' => []]]);
    $me = ['id' => HrisDwAkun::principalId($id), 'name' => 'Layar Uji'];
    expect(app(HrisDwKehadiranService::class)->status(PunchRules::ms(), null))->toMatchArray(['aktif' => false, 'alasan' => 'belum_aktif'])
        ->and(array_intersect(array_column(app(HrisPerhatianService::class)->untuk($me), 'kode'), ['belum_masuk', 'belum_pulang']))->toBe([]);
});

it('keeps the staff me/today unchanged', function () {
    hrisSettings();
    $d = test()->withToken(hrisToken('u-dwipa'))->getJson('/api/v1/hris/me/today')->assertOk()->json('data');
    expect($d)->not->toHaveKeys(['absen_dw', 'ajuan_hari_ini']);
});

it('lets HR reset the face of a DW by its dw: id', function () {
    absenNyalakan();
    [$id] = absenDw('081200001023');
    hrisMakeHr('u-dwipa');
    $t = hrisToken('u-dwipa');
    test()->withToken($t)->deleteJson('/api/v1/hris/faces/dw:'.$id)->assertOk()->assertJsonPath('data.direset', true);
    expect(HrisWajah::query()->where('user_id', 'dw:'.$id)->where('status', 'AKTIF')->exists())->toBeFalse();
});

it('shows a DW punch in the HR queue with the DW name and the assignment divisi', function () {
    absenNyalakan();
    [$id, $me] = absenDw('081200001024');
    $d = absenHari(-3);
    absenAjuan($id, $d, '08:00', '12:00');
    absenKetuk($me, 'MASUK', $d, '15:30', ['alasan' => 'Telat sekali']);
    $q = app(HrisAttendanceService::class)->queue(null);
    $row = collect($q)->firstWhere('user_id', $me['id']);
    expect($row)->toMatchArray(['nama' => 'Absen 081200001024', 'divisi' => 'floor', 'status' => 'MENUNGGU']);
});
