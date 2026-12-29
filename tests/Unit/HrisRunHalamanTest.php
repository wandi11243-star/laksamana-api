<?php

use App\Modules\Hris\Services\HrisRunHalaman;

it('cuts one page and keeps names and columns for the whole run', function () {
    $baris = [
        ['user_id' => 'a', 'nama' => 'Ani', 'lembur' => 0, 'komponen' => [['kode' => 'um', 'nama' => 'Uang makan', 'nilai' => 0]]],
        ['user_id' => 'b', 'nama' => 'Budi', 'lembur' => 20000, 'bpjs_karyawan' => ['jht' => 100], 'sumber_hadir' => 'bawaan', 'tunjangan_jabatan' => 5],
    ];
    $hasil = HrisRunHalaman::buat(['baris' => $baris, 'total_thp' => 9], ['page' => 1, 'per_page' => 1]);

    expect($hasil['data']['baris'])->toHaveCount(1)
        ->and($hasil['data']['total_thp'])->toBe(9)
        ->and($hasil['meta']['total'])->toBe(2)
        ->and(array_column($hasil['meta']['kru'], 'nama'))->toBe(['Ani', 'Budi'])
        ->and($hasil['meta']['kolom'])->toMatchArray([
            'komponen' => [], 'lembur' => true, 'bpjs' => true, 'thr' => false,
            'tunjangan_jabatan' => true, 'tanpa_jadwal' => 1,
        ]);
});
