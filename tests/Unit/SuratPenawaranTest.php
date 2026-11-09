<?php

use App\Modules\Hris\Services\SuratPenawaran;

it('formats Roman months and offer numbers', function () {
    expect(SuratPenawaran::romawi(11))->toBe('XI')
        ->and(SuratPenawaran::nomor(1, 'OL/HRD/LMB', '2026-11-10'))->toBe('001/OL/HRD/LMB/XI/2026');
});

it('calculates training and contract periods without overflowing month ends', function () {
    expect(SuratPenawaran::periodeTraining('2026-01-31', 1))->toBe(['mulai' => '2026-01-31', 'selesai' => '2026-02-27'])
        ->and(SuratPenawaran::periodeKontrak('2026-02-27', 1))->toBe(['mulai' => '2026-02-28', 'selesai' => '2026-03-28']);
});

it('sums component amounts and formats rupiah', function () {
    expect(SuratPenawaran::total([['nominal' => 1200000], ['nominal' => null], ['nominal' => 900000]]))->toBe(2100000)
        ->and(SuratPenawaran::rupiah(2100000))->toBe('Rp 2.100.000,-')
        ->and(SuratPenawaran::rupiah(2720000, false))->toBe('Rp 2.720.000');
});
