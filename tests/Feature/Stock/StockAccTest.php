<?php

use App\Modules\Stock\Services\StockAcc;
use App\Support\Modules;

/*
 * Approval Order (ACC Head). Skipped where `order_acc` does not exist (the old backend creates it at runtime).
 * u-andry: ordering + purchasing (not admin).
 */

beforeEach(function () {
    StockAcc::lupakan();
    if (! StockAcc::tersedia()) {
        $this->markTestSkipped('order_acc does not exist on this database');
    }
});

function accTestRequest(array $over = []): string
{
    $id = 'ACC-tes-'.bin2hex(random_bytes(3));
    Modules::db('stock')->insert('INSERT INTO `order_acc`
        (`id`,`waktu`,`pemohon_id`,`pemohon`,`divisi`,`tim`,`tgl_datang`,`status`,`data`) VALUES (?,?,?,?,?,?,?,?,?)', [
        $id, now('Asia/Jakarta')->format('Y-m-d H:i:s'), $over['pemohon_id'] ?? 'u-orang-lain', 'Orang Lain',
        $over['divisi'] ?? 'zz-divisi-tes', 'Kitchen', '2031-05-01', 'menunggu',
        json_encode(['orders' => [['item' => 'Tes ACC', 'qty' => 5, 'unit' => 'Kg', 'note' => '-', 'tglDatang' => '2031-05-01', 'pic' => 'Orang Lain']],
            'batchId' => '', 'batchName' => '']),
    ]);

    return $id;
}

it('decides the members of a division held with perlu()', function () {
    $peta = ['u-head' => ['kitchen']];
    $anggota = ['id' => 'u-1', 'keterangan' => 'Kitchen', 'modules' => ['ordering'], 'adminModules' => [], 'headDivisi' => []];
    expect(StockAcc::perlu($anggota, $peta))->toBe(['kitchen'])
        ->and(StockAcc::perlu(['headDivisi' => ['kitchen']] + $anggota, $peta))->toBe([])
        ->and(StockAcc::perlu(['adminModules' => ['ordering']] + $anggota, $peta))->toBe([])
        ->and(StockAcc::perlu(['keterangan' => 'Bar'] + $anggota, $peta))->toBe([])
        ->and(StockAcc::perlu(['keterangan' => ''] + $anggota, $peta))->toBe([])
        ->and(StockAcc::perlu(null, $peta))->toBe([]);
});

it('lists the caller\'s own requests and lets them withdraw one', function () {
    $user = officeUser('u-andry');
    $token = loginAs($user);
    $id = accTestRequest(['pemohon_id' => $user['id']]);

    $l = test()->withToken($token)->getJson('/api/v1/stock/approvals')->assertOk();
    expect(collect($l->json('data.milik'))->pluck('id'))->toContain($id);

    test()->withToken($token)->postJson("/api/v1/stock/approvals/$id/cancel")->assertOk();
    test()->withToken($token)->postJson("/api/v1/stock/approvals/$id/cancel")->assertStatus(409);
});

it('refuses a decision from someone who does not head the division', function () {
    $token = loginAs(officeUser('u-andry'));
    $id = accTestRequest();

    test()->withToken($token)->postJson("/api/v1/stock/approvals/$id/decision", ['keputusan' => 'setuju'])
        ->assertStatus(403);
});

it('lets the head change the quantity (decimals too) and the unit', function () {
    $id = accTestRequest();
    $head = ['id' => 'u-head', 'name' => 'Head Tes', 'modules' => ['ordering'], 'adminModules' => ['ordering'], 'headDivisi' => []];

    $res = app(StockAcc::class)->putus($head, $id, (object) ['keputusan' => 'setuju', 'orders' => [(object) ['qty' => 0.1, 'unit' => 'Pack']]]);

    expect($res['status'])->toBe('success');
    $o = Modules::db('stock')->selectOne('SELECT `qty`, `unit`, `data` FROM `orders` WHERE `batch_id` = ?', [$res['batchId']]);
    expect((float) $o->qty)->toBe(0.1)
        ->and($o->unit)->toBe('Pack')
        ->and(json_decode($o->data)->note)->toBe('diubah head 5 Kg→0.1 Pack');
});

it('keeps the requested unit when the head sends none', function () {
    $head = ['id' => 'u-head', 'name' => 'Head Tes', 'modules' => ['ordering'], 'adminModules' => ['ordering'], 'headDivisi' => []];
    foreach ([['qty' => 3], ['qty' => 3, 'unit' => ' ']] as $ubah) {
        $res = app(StockAcc::class)->putus($head, accTestRequest(), (object) ['keputusan' => 'setuju', 'orders' => [(object) $ubah]]);
        $o = Modules::db('stock')->selectOne('SELECT `unit`, `data` FROM `orders` WHERE `batch_id` = ?', [$res['batchId']]);
        expect($o->unit)->toBe('Kg')->and(json_decode($o->data)->note)->toBe('diubah head 5→3');
    }
});
