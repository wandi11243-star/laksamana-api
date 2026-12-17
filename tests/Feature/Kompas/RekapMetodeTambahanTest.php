<?php

use App\Modules\Kompas\Services\KompasState;

/*
 * Payment methods added in Pengaturan Cashier (Dec 2026) reach Rekap
 * Penjualan: their MDR marks are stored, not dropped. On core, so no legacy
 * dump is needed.
 */
beforeEach(fn () => config(['laksamana.modules.kompas.connection' => 'core']));

it('stores the rekap marks of a method added in Cashier and still refuses unknown ones', function () {
    $k = app(KompasState::class);
    $k->saveAll(['reports' => [], 'cashier_payment_methods' => [
        ['k' => 'cash', 'n' => 'Cash', 'nonaktif' => true],
        ['k' => 'transfer_bni', 'n' => 'Transfer BNI'],
    ]], null);

    $isi = ['transfer_bni' => '199.000', 'asing' => 5, 'cash' => 7];
    $out = $k->saveRekap(['hari' => ['2026-12-17' => ['aktual' => $isi, 'mdrManual' => $isi, 'esb' => ['transfer_bni' => true, 'asing' => true]]]]);

    $r = $k->assoc()['reports']['2026-12-17'];
    expect($r['aktual'])->toBe(['transfer_bni' => 199000])
        ->and($r['mdrManual'])->toBe(['transfer_bni' => 199000])
        ->and($r['esb'])->toBe(['transfer_bni' => true])
        ->and($out['takDikenal'])->toBe(['asing']);
});
