<?php

use App\Modules\Hris\Services\PesanRekrutmen;

it('renders recruitment messages and formats WIB values', function () {
    expect(PesanRekrutmen::render('Hai {nama} {asing}', ['nama' => 'Rina']))->toBe('Hai Rina {asing}')
        ->and(PesanRekrutmen::hari('2026-11-11'))->toBe('Rabu')
        ->and(PesanRekrutmen::tanggal('2026-11-11'))->toBe('11 November 2026')
        ->and(PesanRekrutmen::tanggalDenganHari('2026-11-17'))->toBe('Selasa, 17 November 2026')
        ->and(PesanRekrutmen::jam(1794366000000))->toBe('10.00')
        ->and(PesanRekrutmen::yangDibawa('KTP.'))->toBe('Mohon membawa KTP. ')
        ->and(PesanRekrutmen::catatan('Bawa ijazah.'))->toBe('Bawa ijazah. ')
        ->and(PesanRekrutmen::gaji(3500000, 'BULAN'))->toBe('gaji Rp 3.500.000 per bulan')
        ->and(PesanRekrutmen::gaji(120000, 'HARI'))->toBe('upah Rp 120.000 per hari')
        ->and(PesanRekrutmen::gaji(120000, 'SHIFT'))->toBe('upah Rp 120.000 per shift')
        ->and(PesanRekrutmen::waUrl('0812-3456', 'Halo Rina'))->toBe('https://wa.me/628123456?text=Halo%20Rina');
});
