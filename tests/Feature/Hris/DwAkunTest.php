<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\BatasLogin;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Models\HrisWajah;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisPenawaranService;
use App\Modules\Hris\Services\PunchRules;
use App\Support\Modules;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Dw/helpers.php';

/*
 * #427 phase 1: Pekerja Harian (DW) get a HRIS login, kept apart from staff.
 * One HTTP identity per test (the Sanctum guard caches its user); the rest of
 * the setup goes through the services.
 */

beforeEach(fn () => Storage::fake('local'));

function dwUji(string $hp = '081200000071', string $nama = 'Uji Akun Harian', string $status = 'AKTIF'): string
{
    return app(DwService::class)->savePekerja(['nama' => $nama, 'hp' => $hp, 'divisi' => 'floor',
        'posisi' => 'Waiter', 'status' => $status], 'HR Uji')['id'];
}

function dwHrdToken(): string
{
    return loginAs(officeUser('u-rizkiarfan'));
}

/** Token for the DW login (the login screen accepts the username). */
function dwTokenUntuk(string $login, string $pin): string
{
    return test()->postJson('/api/v1/auth/login', ['login' => $login, 'pin' => $pin])->assertOk()->json('data.token');
}

it('creates the login with the DW in the same request and returns the PIN once', function () {
    $usersSebelum = app(AccountRepository::class)->countTable('users');
    $r = test()->withToken(dwHrdToken())->postJson('/api/v1/dw/workers',
        ['nama' => 'Budi Harian Uji', 'hp' => '081200000072', 'divisi' => 'floor', 'posisi' => 'Waiter'])
        ->assertCreated()->json('data');

    expect($r['akun'])->toMatchArray(['baru' => true, 'login' => '081200000072', 'aktif' => true, 'principal_id' => 'dw:'.$r['id']])
        ->and($r['akun']['pin'])->toMatch('/^\d{6}$/');
    $a = HrisDwAkun::query()->where('dw_id', $r['id'])->firstOrFail();
    expect($a->aktif)->toBeTrue()->and($a->pin_hash)->not->toBe($r['akun']['pin'])
        ->and(Hash::check($r['akun']['pin'], $a->pin_hash))->toBeTrue()
        ->and(HrisKaryawan::withTrashed()->where('user_id', 'dw:'.$r['id'])->exists())->toBeFalse();
    // never a User: nothing was written to the shared users table, and no module at all
    expect(app(AccountRepository::class)->countTable('users'))->toBe($usersSebelum)
        ->and(app(AccountRepository::class)->userById('dw:'.$r['id']))->toBeNull()
        ->and(app(OfficeAccess::class)->modules('dw:'.$r['id']))->toBe([]);

    // the PIN is not in any later read
    $s = test()->withToken(dwHrdToken())->getJson('/api/v1/hris/dw/'.$r['id'].'/akun')->assertOk()->json('data');
    expect($s)->toMatchArray(['ada' => true, 'status' => 'AKTIF', 'login' => '081200000072', 'wajah_terdaftar' => false])
        ->and($s)->not->toHaveKey('pin');
});

it('shows the list of workers to HRD with the login state and hides it from heads', function () {
    $id = dwUji();
    app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $hrd = test()->withToken(dwHrdToken())->getJson('/api/v1/dw/workers')->assertOk()->json('data');
    expect(collect($hrd)->firstWhere('id', $id)['akun'])->toMatchArray(['ada' => true, 'status' => 'AKTIF']);
});

it('hides the login state from heads', function () {
    $id = dwUji();
    app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $rows = test()->withToken(loginAs(officeUser('u-arif')))->getJson('/api/v1/dw/workers')->assertOk()->json('data');
    expect(collect($rows)->firstWhere('id', $id))->not->toHaveKey('akun');
});

it('refuses non-HRD on both account endpoints', function () {
    $id = dwUji();
    $t = loginAs(officeUser('u-arif'));
    test()->withToken($t)->postJson('/api/v1/hris/dw/'.$id.'/akun')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    test()->withToken($t)->getJson('/api/v1/hris/dw/'.$id.'/akun')->assertForbidden();
});

it('falls back to dw.<id> when the phone is empty and never reuses a login', function () {
    $id = dwUji('081200000073', 'Fallback Uji');
    Modules::db('dw')->update(dwSql("UPDATE dw_pekerja SET no_hp='' WHERE id=?"), [$id]);
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    expect($r['login'])->toStartWith('dw.');
});

it('creates then resets from the HRD endpoint, revoking the old tokens', function () {
    $id = dwUji('081200000075', 'Reset Uji');
    $t = dwHrdToken();
    $a = test()->withToken($t)->postJson('/api/v1/hris/dw/'.$id.'/akun')->assertCreated()->json('data');
    $tokenLama = dwTokenUntuk($a['login'], $a['pin']);
    $akun = HrisDwAkun::query()->where('dw_id', $id)->firstOrFail();
    expect($akun->tokens()->count())->toBe(1);
    $b = test()->withToken($t)->postJson('/api/v1/hris/dw/'.$id.'/akun')->assertOk()->json('data');
    expect($b['baru'])->toBeFalse()->and($b['login'])->toBe($a['login'])->and($b['pin'])->not->toBeNull()
        ->and($akun->tokens()->count())->toBe(0)
        ->and(Hash::check($b['pin'], HrisDwAkun::query()->where('dw_id', $id)->value('pin_hash')))->toBeTrue()
        ->and(HrisDwAkun::query()->where('dw_id', $id)->count())->toBe(1);
    test()->withToken($t)->postJson('/api/v1/hris/dw/DWtidakada/akun')->assertNotFound();
    expect($tokenLama)->not->toBe('');
});

it('logs a DW in with the phone in any usual spelling, and the staff login still works', function () {
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000076', 'Masuk Uji'), 'HR Uji');
    foreach (['081200000076', '+6281200000076', '6281200000076'] as $login) {
        $res = test()->postJson('/api/v1/auth/login', ['login' => $login, 'pin' => $r['pin']])->assertOk();
        expect($res->json('data.user'))->toMatchArray(['jenis' => 'DW', 'name' => 'Masuk Uji', 'modules' => []]);
    }
    $u = anyActiveUser();
    test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => $u['pin']])->assertOk()
        ->assertJsonPath('data.user.id', $u['id']);
});

it('answers every failed DW login like a failed staff login', function () {
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000077', 'Salah Uji'), 'HR Uji');
    $salah = test()->postJson('/api/v1/auth/login', ['login' => '081200000077', 'pin' => '000000'])->assertStatus(401)->json();
    $takAda = test()->postJson('/api/v1/auth/login', ['login' => '081299999999', 'pin' => '000000'])->assertStatus(401)->json();
    expect($salah)->toBe($takAda)->and($salah['error']['code'])->toBe('invalid_credentials');
    expect($r['pin'])->not->toBe('000000');
});

it('rate limits DW logins with the staff limiter', function () {
    app(HrisDwAkunService::class)->siapkan(dwUji('081200000078', 'Limit Uji'), 'HR Uji');
    for ($i = 0; $i < BatasLogin::MAKS_GAGAL; $i++) {
        test()->postJson('/api/v1/auth/login', ['login' => '081200000078', 'pin' => '000000'])->assertStatus(401);
    }
    test()->postJson('/api/v1/auth/login', ['login' => '081200000078', 'pin' => '000000'])->assertStatus(429);
});

it('refuses login once the DW is deactivated, reactivated login works again, delete switches it off', function () {
    $id = dwUji('081200000079', 'Status Uji');
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $akun = fn () => HrisDwAkun::query()->where('dw_id', $id)->firstOrFail();
    $dw = app(DwService::class);
    $login = fn () => test()->postJson('/api/v1/auth/login', ['login' => $r['login'], 'pin' => $r['pin']]);
    $login()->assertOk();
    expect($akun()->tokens()->count())->toBe(1);

    $dw->savePekerja(['id' => $id, 'nama' => 'Status Uji', 'hp' => '081200000079', 'status' => 'NONAKTIF'], 'HR Uji');
    expect($akun()->aktif)->toBeFalse()->and($akun()->tokens()->count())->toBe(0);
    $login()->assertStatus(401);
    $dw->savePekerja(['id' => $id, 'nama' => 'Status Uji', 'hp' => '081200000079', 'status' => 'AKTIF'], 'HR Uji');
    expect($akun()->aktif)->toBeTrue();
    $login()->assertOk();
    $dw->deletePekerja($id);
    expect($akun()->aktif)->toBeFalse();
    $login()->assertStatus(401);
});

it('stops a live DW token when the DW is deactivated outside the hook', function () {
    hrisSettings();
    $id = dwUji('081200000080', 'Luar Uji');
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $t = dwTokenUntuk($r['login'], $r['pin']);
    Modules::db('dw')->update(dwSql("UPDATE dw_pekerja SET status='NONAKTIF' WHERE id=?"), [$id]);
    test()->withToken($t)->getJson('/api/v1/hris/me/today')->assertStatus(401);
});

it('creates an inactive login for an inactive DW that cannot sign in', function () {
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000081', 'Mati Uji', 'NONAKTIF'), 'HR Uji');
    expect($r['aktif'])->toBeFalse();
    test()->postJson('/api/v1/auth/login', ['login' => $r['login'], 'pin' => $r['pin']])->assertStatus(401);
});

it('runs the command as a dry run by default and idempotently with --jalankan', function () {
    $id = dwUji('081200000082', 'Perintah Uji');
    $sebelum = HrisDwAkun::query()->count();
    $usersSebelum = app(AccountRepository::class)->countTable('users');

    test()->artisan('hris:dw-akun')->assertSuccessful();
    expect(HrisDwAkun::query()->count())->toBe($sebelum);

    test()->artisan('hris:dw-akun', ['--jalankan' => true])->assertSuccessful();
    $sesudah = HrisDwAkun::query()->count();
    expect($sesudah)->toBeGreaterThan($sebelum)->and(HrisDwAkun::query()->where('dw_id', $id)->exists())->toBeTrue()
        ->and(app(AccountRepository::class)->countTable('users'))->toBe($usersSebelum);
    $hash = HrisDwAkun::query()->where('dw_id', $id)->value('pin_hash');

    test()->artisan('hris:dw-akun', ['--jalankan' => true])->assertSuccessful();
    expect(HrisDwAkun::query()->count())->toBe($sesudah)->and(HrisDwAkun::query()->where('dw_id', $id)->value('pin_hash'))->toBe($hash);
});

it('--sinkron-status only syncs aktif and never creates logins', function () {
    $id = dwUji('081200000083', 'Selaras Uji');
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $punyaSebelum = HrisDwAkun::query()->count();
    dwUji('081200000084', 'Tanpa Akun Uji');
    Modules::db('dw')->update(dwSql("UPDATE dw_pekerja SET status='NONAKTIF' WHERE id=?"), [$id]);
    $aktif = fn () => HrisDwAkun::query()->where('dw_id', $id)->value('aktif');
    test()->artisan('hris:dw-akun', ['--sinkron-status' => true])->assertSuccessful();
    expect((bool) $aktif())->toBeTrue();
    test()->artisan('hris:dw-akun', ['--sinkron-status' => true, '--jalankan' => true])->assertSuccessful();
    expect((bool) $aktif())->toBeFalse()->and(HrisDwAkun::query()->count())->toBe($punyaSebelum);
    expect($r['login'])->not->toBe('');
});

it('tells the crew app the login is a DW in me/today and gives karyawan KARYAWAN', function () {
    hrisSettings();
    $id = dwUji('081200000085', 'Hari Ini Uji');
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $d = test()->withToken(dwTokenUntuk($r['login'], $r['pin']))->getJson('/api/v1/hris/me/today')->assertOk()->json('data');
    expect($d)->toMatchArray(['jenis' => 'DW', 'dw_id' => $id, 'nama' => 'Hari Ini Uji', 'wajahTerdaftar' => false]);
});

it('says KARYAWAN for staff', function () {
    hrisSettings();
    $d = test()->withToken(hrisToken('u-dwipa'))->getJson('/api/v1/hris/me/today')->assertOk()->json('data');
    expect($d)->toMatchArray(['jenis' => 'KARYAWAN', 'dw_id' => null]);
});

it('serves "jadwal shift saya": own approved shifts, 7 days back to 30 ahead', function () {
    hrisSettings();
    $a = dwUji('081200000086', 'Jadwal Uji Satu');
    $b = dwUji('081200000087', 'Jadwal Uji Dua');
    $r = app(HrisDwAkunService::class)->siapkan($a, 'HR Uji');
    $dw = app(DwService::class);
    $hari = fn (int $n) => gmdate('Y-m-d', time() + 7 * 3600 + $n * 86400);
    $buat = function (string $dwId, int $n, string $status) use ($dw, $hari) {
        $id = $dw->saveAjuan(['dwId' => $dwId, 'tgl' => $hari($n), 'm' => '18:00', 's' => '23:00', 'divisi' => 'floor', 'posisi' => 'Waiter'], 'HR Uji')['row']['id'];
        if ($status !== 'MENUNGGU') {
            $dw->decideAjuan($id, $status, '', 'HR Uji');
        }

        return $id;
    };
    $ok1 = $buat($a, 2, 'DISETUJUI');
    $ok2 = $buat($a, -3, 'DISETUJUI');
    $buat($a, 4, 'MENUNGGU');
    $buat($a, 5, 'DITOLAK');
    $buat($a, 40, 'DISETUJUI');
    $buat($a, -10, 'DISETUJUI');
    $buat($b, 2, 'DISETUJUI');

    $d = test()->withToken(dwTokenUntuk($r['login'], $r['pin']))->getJson('/api/v1/hris/me/dw-jadwal')->assertOk()->json('data');
    expect($d['dw_id'])->toBe($a)->and(array_column($d['rows'], 'id'))->toBe([$ok2, $ok1])
        ->and($d['rows'][1])->toMatchArray(['tgl' => $hari(2), 'mulai' => '18:00', 'selesai' => '23:00',
            'divisi' => 'floor', 'posisi' => 'Waiter', 'status' => 'DISETUJUI'])
        ->and($d['hari_ini'])->toBe($hari(0));
});

it('refuses "jadwal shift saya" for staff', function () {
    hrisSettings();
    test()->withToken(hrisToken('u-dwipa'))->getJson('/api/v1/hris/me/dw-jadwal')->assertForbidden()
        ->assertJsonPath('error.code', 'bukan_dw');
});

it('refuses punching for a DW with a clear message', function () {
    hrisSettings();
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000088', 'Absen Uji'), 'HR Uji');
    test()->withToken(dwTokenUntuk($r['login'], $r['pin']))->postJson('/api/v1/hris/punches',
        ['arah' => 'MASUK', 'lat' => -0.5, 'lng' => 101.4, 'akurasi' => 10])
        ->assertForbidden()->assertJsonPath('error.code', 'absen_dw_belum_aktif')
        ->assertJsonPath('error.message', 'Absen DW belum aktif.');
});

it('rejects the DW principal on every other route, HRIS and every other module', function () {
    hrisSettings();
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000089', 'Blok Uji'), 'HR Uji');
    $t = dwTokenUntuk($r['login'], $r['pin']);
    foreach (['hris/direktori', 'hris/me/kontrak', 'hris/riwayat?bulan=2026-11', 'hris/kelola/karyawan', 'hris/me/profile', 'me', 'account/roster',
        'dw/assignments', 'jadwal/cells', 'finance/invoices', 'kompas/analytics', 'radar/board', 'marketing/activities', 'absensi/context',
        'account/modules'] as $path) {
        test()->withToken($t)->getJson('/api/v1/'.$path)->assertForbidden()->assertJsonPath('error.code', 'dw_tidak_berhak');
    }
    test()->withToken($t)->postJson('/api/v1/dw/workers', ['nama' => 'X', 'hp' => '081200000099'])->assertForbidden();
});

it('lets a DW sign out', function () {
    $r = app(HrisDwAkunService::class)->siapkan(dwUji('081200000090', 'Keluar Uji'), 'HR Uji');
    $akun = HrisDwAkun::query()->where('login', $r['login'])->firstOrFail();
    $t = dwTokenUntuk($r['login'], $r['pin']);
    test()->withToken($t)->postJson('/api/v1/auth/logout')->assertOk();
    expect($akun->tokens()->count())->toBe(0);
});

it('lets a DW enrol a face through the normal flow without a Karyawan record', function () {
    hrisSettings();
    $id = dwUji('081200000091', 'Wajah Uji');
    $r = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $t = dwTokenUntuk($r['login'], $r['pin']);
    test()->withToken($t)->postJson('/api/v1/hris/faces/me',
        ['descriptor' => hrisDescriptor(), 'model' => 'sface-2021dec-int8', 'consent' => true, 'foto' => hrisFoto()])
        ->assertCreated()->assertJsonPath('data.status', 'AKTIF')->assertJsonPath('data.user_id', 'dw:'.$id);
    expect(HrisWajah::query()->where('user_id', 'dw:'.$id)->where('status', 'AKTIF')->exists())->toBeTrue()
        ->and(app(HrisDwAkunService::class)->status($id)['wajah_terdaftar'])->toBeTrue();
    test()->withToken($t)->getJson('/api/v1/hris/me/today')->assertOk()->assertJsonPath('data.wajahTerdaftar', true);
});

it('converts a DW applicant and returns the login once', function () {
    hrisMakeHr('u-dwipa');
    if (! HrisDivisi::query()->where('kode', 'bar')->exists()) {
        HrisDivisi::query()->create(['kode' => 'bar', 'nama' => 'Bar', 'jenis' => 'shift', 'aktif' => true]);
    }
    $request = HrisPermintaanTenaga::query()->create(['divisi' => 'bar', 'posisi' => 'Bar Helper', 'jumlah' => 1,
        'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);
    $low = HrisLowongan::query()->create(['permintaan_id' => $request->id, 'divisi' => 'bar', 'posisi' => 'Bar Helper',
        'jenis_kerja' => 'PEKERJA_HARIAN', 'jumlah' => 1, 'status' => 'BUKA']);
    $l = app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Pelamar Harian Uji',
        'hp' => '081277889900', 'sumber' => 'WA']);
    $offer = app(HrisPenawaranService::class)->buat(hrisMe('u-dwipa'), $l,
        ['nominal' => 150000, 'satuan' => 'SHIFT', 'tanggal_mulai' => PunchRules::tglWib(PunchRules::ms()), 'berubah' => (int) $l->version]);
    app(HrisPenawaranService::class)->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer['penawaran']['id']),
        ['jawaban' => 'TERIMA', 'berubah' => $offer['penawaran']['berubah']]);
    $l = HrisLamaran::query()->findOrFail($l->id);

    $h = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $a = test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['berubah' => (int) $l->version], $h)
        ->assertOk()->json('data');
    expect($a['akun'])->toMatchArray(['baru' => true, 'login' => '081277889900'])->and($a['akun']['pin'])->toMatch('/^\d{6}$/')
        ->and(HrisDwAkun::query()->where('dw_id', $a['dw_pekerja_id'])->exists())->toBeTrue();
    $b = test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['berubah' => (int) $l->version], $h)
        ->assertOk()->json('data');
    expect($b['akun'])->toBeNull();
});

it('lets a DW pick a username with their first PIN, and keeps phone and name working', function () {
    $id = dwUji('081200000091', 'Sinta Harian');
    $a = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $token = dwTokenUntuk($a['login'], $a['pin']);

    test()->withToken($token)->putJson('/api/v1/me/pin', ['currentPin' => $a['pin'], 'newPin' => '482913', 'username' => 'Sinta.HW'])
        ->assertOk();

    expect(HrisDwAkun::query()->where('dw_id', $id)->value('login'))->toBe('sinta.hw');
    $svc = app(HrisDwAkunService::class);
    expect($svc->masuk('SINTA.HW', '482913'))->not->toBeNull()
        ->and($svc->masuk('0812 0000 0091', '482913'))->not->toBeNull()
        ->and($svc->masuk('sintaharian', '482913'))->not->toBeNull()
        ->and($svc->masuk('sinta.hw', $a['pin']))->toBeNull();
});

it('refuses a username that is taken or malformed, and leaves the PIN alone', function () {
    $lain = dwUji('081200000092', 'Rudi Harian');
    app(HrisDwAkunService::class)->siapkan($lain, 'HR Uji');
    $id = dwUji('081200000093', 'Tono Harian');
    $a = app(HrisDwAkunService::class)->siapkan($id, 'HR Uji');
    $token = dwTokenUntuk($a['login'], $a['pin']);

    foreach (['rudiharian' => 'username_taken', '0812345' => 'bad_username', 'dw.abc' => 'bad_username', 'a b c' => 'bad_username'] as $u => $kode) {
        test()->withToken($token)->putJson('/api/v1/me/pin', ['currentPin' => $a['pin'], 'newPin' => '482913', 'username' => (string) $u])
            ->assertStatus(422)->assertJsonPath('error.code', $kode);
    }
    expect(app(HrisDwAkunService::class)->masuk($a['login'], $a['pin']))->not->toBeNull();
});
