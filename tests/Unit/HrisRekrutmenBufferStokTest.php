<?php

use App\Modules\Hris\Services\HrisRekrutmenBufferService as B;

it('lists positions by fill ratio, lowest first, with open vacancies flagged', function () {
    $kelompok = [
        ['posisi' => 'Server', 'jumlah' => 2],
        ['posisi' => 'Kasir', 'jumlah' => 1],
    ];
    $stok = B::susunStok($kelompok, ['Server' => 4, 'kasir' => 1, 'Barista' => 2], ['Barista', 'barista ']);

    expect(array_column($stok, 'posisi'))->toBe(['Barista', 'Server', 'Kasir'])
        ->and($stok[0])->toBe(['posisi' => 'Barista', 'siap' => 0, 'target' => 2, 'dibutuhkan' => true])
        ->and($stok[1])->toBe(['posisi' => 'Server', 'siap' => 2, 'target' => 4, 'dibutuhkan' => false])
        ->and($stok[2]['target'])->toBe(1);
});

it('keeps positions without a target after those below target, and ignores zero targets', function () {
    $stok = B::susunStok([['posisi' => 'Cook', 'jumlah' => 3]], ['Steward' => 0, 'Captain' => 1], []);

    expect(array_column($stok, 'posisi'))->toBe(['Captain', 'Cook'])
        ->and($stok[1]['target'])->toBe(0);
});
