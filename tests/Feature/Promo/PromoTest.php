<?php

use App\Modules\Reservasi\Services\ReservasiMembers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * /api/v1/promo (docs/api/promo.md). Greenfield on `core`; users are made
 * here, inside the per-test transaction. The clock is fixed at a Wednesday
 * 13:00 WIB so day and hour rules are stable.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 13:00', 'Asia/Jakarta'));
    $db = DB::connection('legacy_account');
    $db->table('modules')->updateOrInsert(['key' => 'promo'], ['label' => 'Promo & Voucher', 'active' => 1, 'urut' => 99]);
    foreach (['bos' => true, 'mkt' => false, 'kasir' => false, 'bar' => false] as $n => $admin) {
        $db->table('users')->updateOrInsert(['id' => "u-promo-{$n}"], ['name' => "promo {$n}", 'username' => "promo{$n}", 'pin' => '246810', 'active' => 1, 'keterangan' => '']);
        $db->table('grants')->updateOrInsert(['user_id' => "u-promo-{$n}", 'module' => 'promo'], ['access' => 1]);
        if ($admin) {
            $db->table('admins')->updateOrInsert(['user_id' => "u-promo-{$n}", 'module' => 'promo']);
        }
    }
});

function sebagai(string $n): mixed
{
    // tests share one app: drop the previous caller's header and cached user
    test()->flushHeaders();
    $token = loginAs(officeUser("u-promo-{$n}"));
    app('auth')->forgetGuards();

    return test()->withToken($token);
}

function atur(string $n, string $peran, array $div): void
{
    sebagai('bos')->putJson("/api/v1/promo/anggota/u-promo-{$n}", ['peran' => $peran, 'div' => $div])->assertOk();
}

/** A valid 10% program; override what a test needs. */
function program(array $over = []): array
{
    return array_replace_recursive([
        'jenis' => 'promo', 'nama' => 'Siang Hemat',
        'manfaat' => ['t' => 'persen', 'n' => 10, 'max' => 20000],
        'syarat' => ['min' => 50000, 'hari' => [0, 1, 2, 3, 4, 5, 6], 'kanal' => ['dine']],
        'mulai' => '2026-12-01', 'selesai' => '2027-01-31',
        'kuota' => ['total' => 10], 'kodeMode' => 'tanpa', 'div' => ['kasir'], 'publik' => true,
    ], $over);
}

function buat(array $over = [], string $oleh = 'bos'): array
{
    return sebagai($oleh)->postJson('/api/v1/promo/program', ['program' => program($over)])->assertCreated()->json('data');
}

function diState(string $id, string $oleh = 'bos'): array
{
    return collect(sebagai($oleh)->getJson('/api/v1/promo/state')->assertOk()->json('data.program'))->firstWhere('id', $id);
}

$bill = fn (string $id, string $no, array $lain = []) => ['program' => $id, 'bill' => $no, 'sub' => 100000, 'kanal' => 'dine', ...$lain];

it('needs a login and the module', function () {
    $this->getJson('/api/v1/promo/state')->assertStatus(401);
});

it('publishes a small program right away and sends a costly one for approval', function () {
    atur('mkt', 'marketing', ['marketing']);

    expect(buat([], 'mkt')['hasil'])->toBe('terbit');

    $besar = buat(['manfaat' => ['n' => 30]], 'mkt');
    expect($besar['hasil'])->toBe('ajukan');

    sebagai('mkt')->postJson("/api/v1/promo/program/{$besar['id']}/setuju", [], ['If-Match' => '1'])->assertStatus(403);
    sebagai('bos')->postJson("/api/v1/promo/program/{$besar['id']}/setuju")->assertStatus(428);
    sebagai('bos')->postJson("/api/v1/promo/program/{$besar['id']}/setuju", [], ['If-Match' => '1'])->assertOk();

    expect(diState($besar['id'])['status'])->toBe('terbit');
});

it('keeps the old version running while a revision waits', function () {
    atur('mkt', 'marketing', ['marketing']);
    $id = buat([], 'mkt')['id'];

    $p = diState($id, 'mkt');
    $baru = program(['manfaat' => ['n' => 40]]);
    sebagai('mkt')->putJson("/api/v1/promo/program/{$id}", ['program' => $baru], ['If-Match' => (string) $p['version']])
        ->assertOk()->assertJsonPath('data.hasil', 'revisi');

    expect(diState($id)['manfaat']['n'])->toBe(10);

    sebagai('bos')->postJson("/api/v1/promo/program/{$id}/setuju", [], ['If-Match' => (string) diState($id)['version']])->assertOk();
    $p = diState($id);
    expect($p['manfaat']['n'])->toBe(40)->and($p['versi'])->toBe(2)->and($p['revisi'])->toBeNull();
});

it('refuses a stale edit', function () {
    $id = buat()['id'];
    sebagai('bos')->putJson("/api/v1/promo/program/{$id}", ['program' => program(['nama' => 'Lain'])], ['If-Match' => '99'])
        ->assertStatus(409)->assertJsonPath('error.code', 'conflict');
});

it('lets the cashier record a use once per bill and gives the quota back on cancel', function () use ($bill) {
    atur('kasir', 'kasir', ['kasir']);
    atur('bar', 'kru', ['bar']);
    $id = buat()['id'];

    sebagai('bar')->postJson('/api/v1/promo/cek', $bill($id, 'B1'))->assertStatus(403);
    sebagai('kasir')->postJson('/api/v1/promo/cek', $bill($id, 'B1'))->assertOk()
        ->assertJsonPath('data.ok', true)->assertJsonPath('data.potong', 10000);

    $x = sebagai('kasir')->postJson('/api/v1/promo/pemakaian', $bill($id, 'B1'))->assertCreated()->json('data');
    expect($x['potong'])->toBe(10000)->and($x['sisa'])->toBe(9);
    sebagai('kasir')->postJson('/api/v1/promo/pemakaian', $bill($id, 'b1'))->assertStatus(422)
        ->assertJsonPath('error.message', 'Promo ini sudah dipakai di bill B1.');

    sebagai('kasir')->postJson("/api/v1/promo/pemakaian/{$x['id']}/batal", ['alasan' => 'salah'])->assertStatus(403);
    sebagai('bos')->postJson("/api/v1/promo/pemakaian/{$x['id']}/batal", ['alasan' => 'salah bill'])->assertOk();
    expect(diState($id)['hitung']['n'])->toBe(0);
});

it('spends a unique voucher only once', function () use ($bill) {
    $id = buat(['kodeMode' => 'unik', 'awalan' => 'uji', 'kuota' => ['total' => 3]])['id'];
    $v = sebagai('bos')->getJson("/api/v1/promo/program/{$id}")->assertOk()->json('data.voucher');
    expect($v)->toHaveCount(3)->and($v[0]['kode'])->toStartWith('UJI-');

    $isi = $bill($id, 'B1', ['kode' => strtolower($v[0]['kode'])]);
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $isi)->assertCreated();
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', ['bill' => 'B2'] + $isi)->assertStatus(422);

    sebagai('bos')->patchJson("/api/v1/promo/voucher/{$v[1]['id']}", ['aksi' => 'batal'])->assertOk();
    $lagi = collect(sebagai('bos')->getJson("/api/v1/promo/program/{$id}")->json('data.voucher'))->countBy('st');
    expect($lagi->all())->toMatchArray(['pakai' => 1, 'batal' => 1, 'siap' => 2]);
});

it('counts the per-guest limit by phone number however it is written', function () use ($bill) {
    $id = buat(['kuota' => ['total' => 10, 'orang' => 1]])['id'];

    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'B1', ['hp' => '0812-3456-7890']))->assertCreated();
    sebagai('bos')->postJson('/api/v1/promo/cek', $bill($id, 'B2', ['hp' => '+62 812 3456 7890']))
        ->assertOk()->assertJsonPath('data.ok', false);
    expect(sebagai('bos')->getJson('/api/v1/promo/riwayat-klien?hp=6281234567890')->json('data'))->toHaveCount(1);
});

it('does not stack programs on one bill unless both allow it', function () use ($bill) {
    $a = buat()['id'];
    $b = buat(['nama' => 'Kedua'])['id'];

    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($a, 'B9'))->assertCreated();
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($b, 'B9'))->assertStatus(422)
        ->assertJsonPath('error.message', 'Bill ini sudah memakai Siang Hemat, tidak bisa digabung.');
});

it('hides costs and other divisions from crew', function () {
    atur('bar', 'kru', ['bar']);
    buat(['manfaat' => ['t' => 'gratis', 'item' => 'kopi'], 'hpp' => 9000]);
    $untukBar = buat(['manfaat' => ['t' => 'gratis', 'item' => 'mocktail'], 'hpp' => 9000, 'div' => ['bar']])['id'];

    $s = sebagai('bar')->getJson('/api/v1/promo/state')->assertOk()->json('data');
    expect($s['program'])->toHaveCount(1)
        ->and($s['program'][0]['id'])->toBe($untukBar)
        ->and($s['program'][0]['hpp'])->toBeNull()
        ->and($s)->not->toHaveKey('nilaiBulanIni');
});

it('shows guests only public running programs, without costs', function () {
    buat(['nama' => 'Terlihat', 'manfaat' => ['t' => 'gratis', 'item' => 'kopi'], 'hpp' => 9000]);
    buat(['nama' => 'Internal', 'publik' => false]);

    $t = sebagai('bos')->getJson('/api/v1/promo/tamu')->assertOk()->json('data');
    expect(array_column($t, 'nama'))->toBe(['Terlihat'])->and($t[0])->not->toHaveKeys(['hpp', 'instr', 'div']);
});

it('kills old voucher codes when a program stops using unique codes', function () use ($bill) {
    $id = buat(['kodeMode' => 'unik', 'kuota' => ['total' => 2]])['id'];
    $kode = sebagai('bos')->getJson("/api/v1/promo/program/{$id}")->json('data.voucher.0.kode');
    $p = diState($id);
    sebagai('bos')->putJson("/api/v1/promo/program/{$id}", ['program' => ['kodeMode' => 'tanpa'] + $p], ['If-Match' => (string) $p['version']])->assertOk();

    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'B1', ['kode' => $kode]))->assertStatus(422);
});

it('refuses to change the code mode once vouchers are handed out', function () {
    $id = buat(['kodeMode' => 'unik', 'kuota' => ['total' => 2]])['id'];
    sebagai('bos')->postJson("/api/v1/promo/program/{$id}/voucher/bagikan", ['jumlah' => 1])->assertOk();
    $p = diState($id);
    sebagai('bos')->putJson("/api/v1/promo/program/{$id}", ['program' => ['kodeMode' => 'tanpa'] + $p], ['If-Match' => (string) $p['version']])
        ->assertStatus(422)->assertJsonPath('error.details.fields.0.0', 'kodeMode');
});

it('keeps a phone number history and partner contacts from crew', function () {
    atur('bar', 'kru', ['bar']);
    sebagai('bos')->postJson('/api/v1/promo/mitra', ['nama' => 'KBI', 'pic' => 'Sari', 'hp' => '0812000'])->assertCreated();

    sebagai('bar')->getJson('/api/v1/promo/riwayat-klien?hp=081200001001')->assertStatus(403);
    sebagai('bar')->getJson('/api/v1/promo/state')->assertJsonPath('data.mitra.0.hp', '')->assertJsonPath('data.mitra.0.pic', '');
});

it('answers odd input without failing', function () use ($bill) {
    $id = buat()['id'];
    sebagai('bos')->postJson('/api/v1/promo/cek', ['kode' => ['a']])->assertStatus(422);
    sebagai('bos')->postJson('/api/v1/promo/cek', $bill($id, 'B1', ['hp' => ['a' => 1], 'sub' => 1e30]))->assertOk();
    sebagai('bos')->postJson('/api/v1/promo/mitra', ['nama' => ['a']])->assertStatus(422);
});

it('gives a member-only program to registered numbers only', function () use ($bill) {
    // the register lives with Reservasi, on core
    config(['laksamana.modules.reservasi.connection' => 'core']);
    $id = buat(['nama' => 'Diskon Member', 'syarat' => ['member' => true]])['id'];
    expect(diState($id)['syarat']['member'])->toBeTrue();
    [$anggota] = app(ReservasiMembers::class)->register('081277700001', 'Uji', 'Uji');

    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'M1'))->assertStatus(422);
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'M1', ['hp' => '081277700002']))
        ->assertStatus(422)->assertJsonPath('error.details.tolak.0', 'Khusus member. Nomor HP ini belum terdaftar.');
    $cek = sebagai('bos')->postJson('/api/v1/promo/cek', $bill($id, 'M1', ['hp' => '+62 812 7770 0001']))->assertOk()->json('data');
    expect($cek['ok'])->toBeTrue()->and(array_column($cek['cek'], 't'))->toContain('Member '.$anggota['kode'].' · Uji, cocokkan namanya');
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'M1', ['hp' => '081277700001']))->assertCreated();
});

it('leaves a program open to everyone unless it says members only', function () use ($bill) {
    $id = buat()['id'];
    expect(diState($id)['syarat']['member'])->toBeFalse();
    sebagai('bos')->postJson('/api/v1/promo/pemakaian', $bill($id, 'N1'))->assertCreated();
});
