<?php

use App\Modules\Finance\Services\Brankas;
use App\Modules\Kompas\Services\InvestorSetelan;
use Illuminate\Support\Facades\Storage;

/* Investor Compass settings + management fee. u-dwipa holds investor (not admin); u-wandi is superadmin. */

beforeEach(fn () => Storage::fake('local'));

it('lets only the investor admin save the settings, with the version', function () {
    $admin = loginAs(officeUser('u-wandi'));
    $v = test()->withToken($admin)->getJson('/api/v1/kompas/investor/settings')->assertOk()->json('meta.version');
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'persen' => 50]]]], ['If-Match' => $v])
        ->assertStatus(422);
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]]], ['If-Match' => 'x'])
        ->assertStatus(409);
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]], 'roles' => ['u-dwipa' => 'management']], ['If-Match' => $v])
        ->assertOk();
});

it('shows a plain investor only their own levels and keeps the fee list from them', function () {
    Storage::disk('local')->put('investor/setelan.json', json_encode(['roles' => ['u-dwipa' => 'investor'], 'fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]]]));
    $res = test()->withToken(loginAs(officeUser('u-dwipa')))->getJson('/api/v1/kompas/investor/settings')->assertOk();
    expect($res->json('data.saya.tingkat.fee'))->toBe(1) // a recipient opens the fee page even as investor
        ->and($res->json('data.saya.tingkat.akses'))->toBe(0)
        ->and($res->json('data.saya.penerimaFee'))->toBeTrue()
        ->and($res->json('data.fee'))->toBeNull()
        ->and($res->json('data.matrix'))->toBeNull();
});

it('refuses the management fee to an investor outside the composition', function () {
    test()->withToken(loginAs(officeUser('u-dwipa')))->getJson('/api/v1/kompas/investor/management-fee')->assertStatus(403);
});

it('hides a management fee deposit from plain investors only (owner, 3 Dec 2026)', function () {
    $brankas = app(Brankas::class);
    $blob = $brankas->read()['data'];
    $blob['investor'] = [
        ['id' => 'management-fee', 'name' => 'Management Fee', 'returns' => [['date' => '2026-02-12', 'amount' => 100000000], ['date' => '2026-05-16', 'amount' => 50000000]]],
        ['name' => 'Dwipa', 'akunId' => 'u-dwipa', 'capital' => '100.000.000', 'returns' => []],
    ];
    $brankas->save($blob, 'fee test');

    $admin = loginAs(officeUser('u-wandi'));
    $div = test()->withToken($admin)->getJson('/api/v1/kompas/investor/summary')->assertOk()->json('data.dividen');
    expect($div['managementFee'])->toEqual(150000000)
        ->and($div['managementFeeAtur'])->toBeTrue()
        ->and($div['managementFeeRiwayat'])->toHaveCount(2);
    $mei = collect($div['managementFeeRiwayat'])->firstWhere('tgl', '2026-05-16');
    expect($mei['tampil'])->toBeTrue();

    test()->withToken($admin)->putJson("/api/v1/kompas/investor/management-fee/{$mei['id']}/tampil", ['tampil' => false])
        ->assertOk()->assertJsonPath('data.tampil', false);

    // the admin still sees both and the full total, the hidden one marked
    $div = test()->withToken($admin)->getJson('/api/v1/kompas/investor/summary')->json('data.dividen');
    expect($div['managementFee'])->toEqual(150000000)
        ->and(collect($div['managementFeeRiwayat'])->firstWhere('id', $mei['id'])['tampil'])->toBeFalse();
});

it('leaves a hidden deposit out of a plain investor\'s list and total, and refuses them the switch', function () {
    $brankas = app(Brankas::class);
    $blob = $brankas->read()['data'];
    $blob['investor'] = [
        ['id' => 'management-fee', 'name' => 'Management Fee', 'returns' => [['date' => '2026-02-12', 'amount' => 100000000], ['date' => '2026-05-16', 'amount' => 50000000]]],
        ['name' => 'Dwipa', 'akunId' => 'u-dwipa', 'capital' => '100.000.000', 'returns' => []],
    ];
    $brankas->save($blob, 'fee test');
    $kunci = InvestorSetelan::kunciFee('management-fee', '2026-05-16', 50000000.0, 1);
    app(InvestorSetelan::class)->aturTampilFee($kunci, false);

    $inv = loginAs(officeUser('u-dwipa'));
    test()->withToken($inv)->putJson("/api/v1/kompas/investor/management-fee/{$kunci}/tampil", ['tampil' => true])->assertStatus(403);
    $div = test()->withToken($inv)->getJson('/api/v1/kompas/investor/summary')->assertOk()->json('data.dividen');
    expect($div['managementFee'])->toEqual(100000000)
        ->and($div['managementFeeAtur'])->toBeFalse()
        ->and($div['managementFeeRiwayat'])->toBe([['tgl' => '2026-02-12', 'nominal' => 100000000]])
        ->and($div['managementFeeBagian'])->toEqual(100000000);
});

it('splits the 2-slot record by its own composition and combines it with the fee (owner, 4 Dec 2026)', function () {
    $brankas = app(Brankas::class);
    $blob = $brankas->read()['data'];
    $blob['investor'] = [
        ['id' => 'management-fee', 'name' => 'Management Fee', 'returns' => [['date' => '2026-02-12', 'amount' => 100000000]]],
        ['id' => 'ivLIN', 'name' => 'PT. Laksamana Indonesia Nusantara', 'ownership' => 20, 'capital' => '1.400.000.000', 'returns' => [['date' => '2026-02-12', 'amount' => 80000000, 'jenis' => 'investor']]],
    ];
    $brankas->save($blob, 'slot test');
    $admin = loginAs(officeUser('u-wandi'));
    $v = test()->withToken($admin)->getJson('/api/v1/kompas/investor/settings')->assertOk()->json('meta.version');
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', [
        'fee' => ['penerima' => [['akunId' => 'u-wandi', 'nama' => 'Wandi', 'persen' => 100]]],
        'slot' => ['recordId' => null, 'penerima' => [['akunId' => 'u-wandi', 'nama' => 'Wandi', 'persen' => 25], ['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 75]]],
    ], ['If-Match' => $v])->assertOk();

    $slot = test()->withToken($admin)->getJson('/api/v1/kompas/investor/management-fee?sumber=slot')->assertOk()->json('data');
    expect($slot['total'])->toEqual(80000000)
        ->and($slot['slot']['recordId'])->toBe('ivLIN')
        ->and($slot['saya']['nominal'])->toEqual(20000000);
    $gabung = test()->withToken($admin)->getJson('/api/v1/kompas/investor/management-fee?sumber=gabung')->json('data');
    expect($gabung['total'])->toEqual(180000000)
        ->and($gabung['saya']['nominal'])->toEqual(120000000)
        ->and($gabung['saya']['persen'])->toBeNull();
    // a seat in the 2-slot split alone opens the fee page
    test()->withToken(loginAs(officeUser('u-dwipa')))->getJson('/api/v1/kompas/investor/management-fee?sumber=slot')
        ->assertOk()->assertJsonPath('data.saya.nominal', 60000000);
});

it('opens event detail and the entertainment roster per role (owner, 4 Dec 2026)', function () {
    $izin = app(InvestorSetelan::class);
    // a plain investor: roster yes, detail no; management: detail with money
    expect($izin->izin('u-dwipa', false)['tingkat'])->toMatchArray(['eventdetail' => 0, 'hiburan' => 1]);
    Storage::disk('local')->put('investor/setelan.json', json_encode(['roles' => ['u-dwipa' => 'management']]));
    expect($izin->izin('u-dwipa', false)['tingkat'])->toMatchArray(['eventdetail' => 2, 'hiburan' => 1])
        ->and($izin->izin('u-wandi', true)['tingkat']['eventdetail'])->toBe(2);

    Storage::disk('local')->put('investor/setelan.json', json_encode(['roles' => ['u-dwipa' => 'investor']]));
    $t = loginAs(officeUser('u-dwipa'));
    test()->withToken($t)->getJson('/api/v1/kompas/investor/agenda/mkt/nope')->assertStatus(403);
    test()->withToken($t)->getJson('/api/v1/kompas/investor/entertainment?dari=2026-12-01&sampai=2026-12-31')
        ->assertOk()->assertJsonStructure(['data' => ['hiburan', 'gagal']]);
    test()->withToken($t)->getJson('/api/v1/kompas/investor/entertainment?dari=2026-12-01&sampai=2027-03-01')->assertStatus(422);

    Storage::disk('local')->put('investor/setelan.json', json_encode(['roles' => ['u-dwipa' => 'management']]));
    app('auth')->forgetGuards();
    test()->withToken($t)->getJson('/api/v1/kompas/investor/agenda/mkt/nope')->assertStatus(404);
});
