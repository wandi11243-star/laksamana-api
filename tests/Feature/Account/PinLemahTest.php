<?php

/*
| Weak Office PINs (LM-SEC-006, Des 2026): the server stops a login on a weak PIN
| from using anything but "ganti PIN", refuses weak new PINs, limits guessing on
| the legacy doors, tells the owner on WhatsApp, and locks accounts that never
| change it within 7 days.
*/

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\PinWajibGanti;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['services.pin_lemah.wa' => null, 'services.pin_lemah.mulai' => null]);
});

function plUser(string $id, string $pin, bool $active = true): array
{
    app(AccountRepository::class)->insertUser(['id' => $id, 'name' => "Pl {$id}", 'pin' => $pin, 'active' => $active ? 1 : 0, 'keterangan' => 'Bar']);
    app(OfficeAccess::class)->forgetUser($id);

    return ['id' => $id, 'name' => "Pl {$id}", 'pin' => $pin];
}

function plToken(array $u): string
{
    $t = test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => $u['pin']])->assertOk()->json('data.token');
    app('auth')->forgetGuards();

    return $t;
}

function plLegacy(array $body): array
{
    return (array) test()->call('POST', '/account-api-mysql/api.php', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
        json_encode($body))->json();
}

it('knows a weak PIN', function () {
    foreach (['', '1111', '0000', '999999', '1234', '4567', '123456', '9876', '3210', '2468', '1212', '112233'] as $p) {
        expect(PinWajibGanti::lemah($p))->toBeTrue("$p should be weak");
    }
    foreach (['5791', '8264', '147258', '1243', '90817', 'kunci-abcdef'] as $p) {
        expect(PinWajibGanti::lemah($p))->toBeFalse("$p should not be weak");
    }
});

it('lets a weak-PIN login reach only /me, PUT /me/pin and logout once enforcement started', function () {
    $u = plUser('u-pl-1', '1111');
    $t = plToken($u);
    // before PIN_LEMAH_MULAI nothing is blocked
    test()->withToken($t)->getJson('/api/v1/account/roster')->assertOk();
    app('auth')->forgetGuards();

    config(['services.pin_lemah.mulai' => now('Asia/Jakarta')->toDateString()]);
    test()->withToken($t)->getJson('/api/v1/account/roster')
        ->assertStatus(403)->assertJsonPath('error.code', 'pin_wajib_ganti');
    app('auth')->forgetGuards();
    test()->withToken($t)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.harusGantiPin', true);
    app('auth')->forgetGuards();

    test()->withToken($t)->putJson('/api/v1/me/pin', ['currentPin' => '1111', 'newPin' => '1234'])
        ->assertStatus(422)->assertJsonPath('error.code', 'weak_pin');
    app('auth')->forgetGuards();
    test()->withToken($t)->putJson('/api/v1/me/pin', ['currentPin' => '1111', 'newPin' => '5791'])->assertOk();
    app('auth')->forgetGuards();
    test()->withToken($t)->getJson('/api/v1/account/roster')->assertOk();
});

it('does not stop a strong PIN or a machine token', function () {
    config(['services.pin_lemah.mulai' => now('Asia/Jakarta')->subDay()->toDateString()]);
    $t = plToken(plUser('u-pl-2', '5791'));
    test()->withToken($t)->getJson('/api/v1/account/roster')->assertOk();
    app('auth')->forgetGuards();

    plUser('u-pl-3', '1111');
    $mesin = app(AccountRepository::class)->tokenOwner('u-pl-3')->createToken('n8n', ['automation:read'])->plainTextToken;
    $r = test()->withToken($mesin)->getJson('/api/v1/account/roster');
    expect($r->json('error.code'))->not->toBe('pin_wajib_ganti');
});

it('refuses a weak PIN on the legacy changePin too', function () {
    $u = plUser('u-pl-4', '5791');
    $sesi = (string) (plLegacy(['action' => 'login', 'name' => $u['name'], 'pin' => '5791'])['user']['token'] ?? '');
    expect($sesi)->not->toBe('');

    expect(plLegacy(['action' => 'changePin', 'sesi' => $sesi, 'newPin' => '0000'])['error'] ?? null)->toBe('bad_pin');
    expect(plLegacy(['action' => 'changePin', 'sesi' => $sesi, 'newPin' => '8264'])['ok'] ?? null)->toBeTrue();
});

it('limits PIN guessing on the legacy login and the callerName+callerPin gate', function () {
    $u = plUser('u-pl-5', '5791');
    RateLimiter::clear('login:127.0.0.1:'.mb_strtolower($u['name']));
    for ($i = 0; $i < 10; $i++) {
        expect(plLegacy(['action' => 'login', 'name' => $u['name'], 'pin' => sprintf('%04d', $i)])['error'] ?? null)->toBe('invalid');
    }
    // the right PIN is refused too until the window ends
    expect(plLegacy(['action' => 'login', 'name' => $u['name'], 'pin' => '5791'])['error'] ?? null)->toBe('too_many_attempts');
    // and v1 shares the same counter
    test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '5791'])->assertStatus(429);

    $a = plUser('u-pl-6', '8264');
    app(AccountRepository::class)->grantAdmin('u-pl-6', '*');
    app(OfficeAccess::class)->forgetUser('u-pl-6');
    RateLimiter::clear('login:127.0.0.1:'.mb_strtolower($a['name']));
    for ($i = 0; $i < 10; $i++) {
        plLegacy(['action' => 'listUsers', 'callerName' => $a['name'], 'callerPin' => sprintf('%04d', $i)]);
    }
    expect(plLegacy(['action' => 'listUsers', 'callerName' => $a['name'], 'callerPin' => '8264'])['ok'] ?? null)->not->toBeTrue();
});

it('tells the owner once a day when someone logs in with a weak PIN', function () {
    config(['services.pin_lemah.wa' => '081200000001', 'services.gowa.url' => 'https://gowa.test',
        'services.gowa.auth' => 'u:p', 'services.gowa.uji' => null]);
    Http::fake(['gowa.test/*' => Http::response(['code' => 'SUCCESS'])]);

    $u = plUser('u-pl-7', '1111');
    plToken($u);
    plToken($u);
    plToken(plUser('u-pl-8', '5791'));

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => $r['phone'] === '6281200000001'
        && str_contains($r['message'], 'u-pl-7') && ! str_contains($r['message'], '1111'));
});

it('locks accounts still on a weak PIN after 7 days, but never a superadmin', function () {
    config(['services.pin_lemah.mulai' => now('Asia/Jakarta')->subDays(10)->toDateString()]);
    plUser('u-pl-a', '1111');                // past the grace: locked
    plUser('u-pl-b', '1111');                // asked 2 days ago: still waiting
    app(PinWajibGanti::class)->tandai('u-pl-b');
    plUser('u-pl-c', '5791');                // strong: untouched
    plUser('u-pl-d', '0000', active: false); // inactive: untouched
    plUser('u-pl-e', '1234');                // superadmin: named, not locked
    app(AccountRepository::class)->grantAdmin('u-pl-e', '*');
    $mesin = app(AccountRepository::class)->tokenOwner('u-pl-a')->createToken('n8n', ['automation:read']);
    $t = plToken(['name' => 'Pl u-pl-a', 'pin' => '1111']);

    Artisan::call('account:kunci-pin-lemah', ['--coba' => true]);
    expect(app(AccountRepository::class)->userById('u-pl-a')['pin'])->toBe('1111');

    Artisan::call('account:kunci-pin-lemah');
    $pin = fn (string $id) => app(AccountRepository::class)->userById($id)['pin'];
    expect($pin('u-pl-a'))->toStartWith('kunci-')
        ->and($pin('u-pl-b'))->toBe('1111')
        ->and($pin('u-pl-c'))->toBe('5791')
        ->and($pin('u-pl-d'))->toBe('0000')
        ->and($pin('u-pl-e'))->toBe('1234')
        ->and(Artisan::output())->toContain('1 dikunci, 1 superadmin');

    // the old PIN says "dikunci, hubungi HRD"; any other PIN stays a plain wrong PIN
    test()->postJson('/api/v1/auth/login', ['login' => 'Pl u-pl-a', 'pin' => '1111'])
        ->assertStatus(403)->assertJsonPath('error.code', 'akun_dikunci');
    test()->postJson('/api/v1/auth/login', ['login' => 'Pl u-pl-a', 'pin' => '9182'])
        ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
    expect(plLegacy(['action' => 'login', 'name' => 'Pl u-pl-a', 'pin' => '1111'])['error'] ?? null)->toBe('akun_dikunci');
    test()->withToken($t)->getJson('/api/v1/me')->assertStatus(401);
    expect($mesin->accessToken->fresh())->not->toBeNull();
});

it('stops saying "dikunci" once HR gave the account a new PIN', function () {
    config(['services.pin_lemah.mulai' => now('Asia/Jakarta')->subDays(10)->toDateString()]);
    plUser('u-pl-f', '1111');
    Artisan::call('account:kunci-pin-lemah');
    test()->postJson('/api/v1/auth/login', ['login' => 'Pl u-pl-f', 'pin' => '1111'])->assertStatus(403);

    app(AccountRepository::class)->updatePinById('u-pl-f', '7351');
    app(OfficeAccess::class)->forgetUser('u-pl-f');
    test()->postJson('/api/v1/auth/login', ['login' => 'Pl u-pl-f', 'pin' => '1111'])
        ->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
    test()->postJson('/api/v1/auth/login', ['login' => 'Pl u-pl-f', 'pin' => '7351'])->assertOk();
});
