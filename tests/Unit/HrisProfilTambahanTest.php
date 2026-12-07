<?php

use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisProfilTambahan as P;

// Pure rules of the extra Karyawan fields; the column check is forced, so no
// database is touched.
afterEach(fn () => P::paksa(null));

it('cleans text, codes and numbers, and turns empty values into null', function () {
    $out = P::bersihkan([
        'tempat_lahir' => '  Tanah   Putih ', 'agama' => ' islam ', 'status_nikah' => 'kawin', 'golongan_darah' => 'ab',
        'alamat_ktp' => " Jl. Syekh\n Zainudin ", 'bpjs_tk' => '1234 5678-901', 'bpjs_kes' => '',
    ]);
    expect($out)->toBe([
        'tempat_lahir' => 'Tanah Putih', 'alamat_ktp' => 'Jl. Syekh Zainudin', 'agama' => 'ISLAM', 'status_nikah' => 'KAWIN',
        'golongan_darah' => 'AB', 'bpjs_tk' => '12345678901', 'bpjs_kes' => null,
    ]);
});

it('only returns the keys that were sent', function () {
    expect(P::bersihkan(['agama' => 'HINDU']))->toBe(['agama' => 'HINDU']);
    expect(P::bersihkan(['alamat' => 'Jl. Lain']))->toBe([]);
});

it('refuses values outside the lists and BPJS numbers of the wrong length', function (array $in, string $pesan) {
    expect(fn () => P::bersihkan($in))->toThrow(HrisError::class, $pesan);
})->with([
    'agama' => [['agama' => 'Pastafari'], 'Agama harus salah satu dari'],
    'status nikah' => [['status_nikah' => 'Rumit'], 'Status nikah harus salah satu dari'],
    'golongan darah' => [['golongan_darah' => 'C'], 'Golongan darah harus salah satu dari'],
    'bpjs terlalu pendek' => [['bpjs_kes' => '123'], 'Nomor BPJS Kesehatan harus 8 sampai 20 angka'],
    'bpjs terlalu panjang' => [['bpjs_tk' => str_repeat('1', 21)], 'Nomor BPJS Ketenagakerjaan harus 8 sampai 20 angka'],
]);

it('stores the values when the columns exist', function () {
    P::paksa(true);
    expect(P::untukTulis(['agama' => 'buddha', 'nik' => 'bukan urusan helper ini']))->toBe(['agama' => 'BUDDHA']);
    expect(P::untukTulis(['nik' => '1']))->toBe([]);
});

it('refuses a real value but accepts empty ones while the columns are missing', function () {
    P::paksa(false);
    expect(P::untukTulis(['agama' => '', 'bpjs_tk' => '', 'tempat_lahir' => '']))->toBe([]);
    expect(fn () => P::untukTulis(['tempat_lahir' => 'Pekanbaru']))->toThrow(HrisError::class, 'belum disiapkan');
});

it('leaves the keys out of a response until the columns exist', function () {
    $k = (object) ['tempat_lahir' => 'Pekanbaru', 'agama' => 'ISLAM', 'status_nikah' => null, 'golongan_darah' => '', 'alamat_ktp' => 'Jl. A',
        'bpjs_tk' => '12345678901', 'bpjs_kes' => null];
    P::paksa(false);
    expect(P::tampil($k))->toBe([]);
    P::paksa(true);
    expect(P::tampil($k))->toBe([
        'tempat_lahir' => 'Pekanbaru', 'agama' => 'ISLAM', 'status_nikah' => null, 'golongan_darah' => null, 'alamat_ktp' => 'Jl. A',
        'bpjs_tk' => '12345678901', 'bpjs_kes' => null,
    ]);
});
