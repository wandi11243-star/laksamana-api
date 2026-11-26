<?php

use App\Modules\Reservasi\Services\ReservasiDanaMasuk as D;

/*
 * The server twin of the Dana Masuk table (laksamana-office-vue
 * dp-reservasi.ts + DanaMasukPanel.vue). Pure, so it runs in CI.
 */

$baris = [
    // Two instalments, one verified; a third without money must not become a row.
    ['id' => 'r1', 'name' => 'Hafizan', 'phone' => '081372405747', 'date' => '2026-11-26', 'dps' => [
        ['id' => 'a', 'amount' => 500000, 'method' => 'QR_CODE'],
        ['id' => 'b', 'amount' => '200000', 'method' => 'Transfer BCA', 'tfStatus' => 'verified',
            'tfDate' => '2026-11-20', 'tfTime' => '10:00', 'tfAmount' => 250000, 'tfName' => 'Sri'],
        ['id' => 'c', 'amount' => 0],
    ]],
    // A flat deposit never lifted into dps[], with an unread image proof.
    ['id' => 'r2', 'name' => 'Doni', 'phone' => '085264313233', 'date' => '2026-11-25',
        'dpStatus' => 'Sudah', 'dpAmount' => 300000, 'dpMethod' => 'QRIS', 'dpProofData' => '@f:r:r2:dp', 'dpProofName' => 'bukti.jpg'],
    ['id' => 'r3', 'name' => 'Tolak', 'phone' => '0811', 'date' => '2026-11-26', 'dps' => [
        ['id' => 'd', 'amount' => 900000, 'method' => 'Cash', 'tfStatus' => 'rejected'],
    ]],
    ['id' => 'r4', 'name' => 'Budi Santoso', 'phone' => '081234500000', 'date' => '2026-11-26'],
];

$kunci = fn (array $out) => array_map(fn ($x) => $x['r']['id'].'#'.$x['ke'], $out['rows']);

it('makes one row per transfer with money, newest first, split by tab', function () use ($baris, $kunci) {
    expect($kunci(D::susun($baris, [])))->toBe(['r1#1', 'r2#1'])
        ->and($kunci(D::susun($baris, ['tab' => 'sudah'])))->toBe(['r1#2'])
        ->and($kunci(D::susun($baris, ['tab' => 'tolak'])))->toBe(['r3#1'])
        // "ke n of m" counts every instalment, the empty one included.
        ->and(D::susun($baris, ['tab' => 'sudah'])['rows'][0]['dari'])->toBe(3);
});

it('names the AI agent bank QR Agent in the filter, the search and the recap', function () use ($baris, $kunci) {
    expect(D::susun($baris, [])['bank'])->toBe(['BCA', 'Cash', 'QR Agent', 'QRIS'])
        ->and($kunci(D::susun($baris, ['bank' => 'QR Agent'])))->toBe(['r1#1'])
        ->and($kunci(D::susun($baris, ['q' => 'qr agent'])))->toBe(['r1#1']);
});

it('sums the cards before the tab and leaves rejected money out of the total', function () use ($baris) {
    $out = D::susun($baris, ['tab' => 'tolak']);

    expect($out['ringkas'])->toMatchArray([
        'jumlah' => 4, 'total' => 1050000, 'terverifikasi' => 250000, 'belum' => 800000, 'ditolak' => 900000,
        'tanpaBukti' => 3, 'belumScan' => 1, 'selisih' => 1, 'cicilan' => 2, 'perlu' => 2, 'sudah' => 1, 'tolak' => 1,
    ])
        ->and($out['ringkas']['perBank'][0])->toBe(['bank' => 'Cash', 'n' => 1, 'sum' => 900000])
        ->and($out['belumPindai'])->toBe(1);
});

it('applies the date range on either basis and reports the fallback rows', function () use ($baris, $kunci) {
    $hari = ['from' => '2026-11-26', 'to' => '2026-11-26'];
    $res = D::susun($baris, $hari);
    $masuk = D::susun($baris, [...$hari, 'basis' => 'masuk']);

    expect($kunci($res))->toBe(['r1#1'])
        ->and($res['perReservasi'])->toBe(['jumlah' => 2, 'total' => 750000])
        // The BCA transfer moved on the 20th, so it leaves the money-in view.
        ->and($res['perMasuk'])->toBe(['jumlah' => 1, 'total' => 500000, 'tanpaTglTf' => 1])
        ->and($res['cadangan'])->toBe(['jumlah' => 0, 'total' => 0])
        ->and($masuk['cadangan'])->toBe(['jumlah' => 2, 'total' => 1400000]);
});

it('narrows by scan state and amount mismatch', function () use ($baris, $kunci) {
    expect($kunci(D::susun($baris, ['status' => 'selisih', 'tab' => 'sudah'])))->toBe(['r1#2'])
        ->and($kunci(D::susun($baris, ['status' => 'belumScan'])))->toBe(['r1#1', 'r2#1'])
        ->and($kunci(D::susun($baris, ['status' => 'semua'])))->toBe(['r1#1', 'r2#1']);
});

it('picks out only the built-in demo rows', function () use ($baris) {
    $tiruan = [...$baris, ['id' => 'r5', 'name' => 'Budi Santoso', 'phone' => '089999', 'date' => '2026-11-26']];

    expect(array_column(D::susun($tiruan, [])['demo'], 'id'))->toBe(['r4']);
});
