<?php

use App\Modules\Hris\Services\HrisDwAbsenManualService;
use Carbon\CarbonImmutable;

// Manual attendance never reaches into the future (the shift itself may be planned far ahead).
it('menolak tanggal sesudah hari ini WIB', function () {
    $sekarang = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta');

    expect(HrisDwAbsenManualService::tanggalBelumTerjadi('2026-12-08', $sekarang))->toBeTrue()
        ->and(HrisDwAbsenManualService::tanggalBelumTerjadi('2027-03-01', $sekarang))->toBeTrue();
});

it('menerima hari ini dan hari yang sudah lewat', function () {
    $sekarang = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta');

    expect(HrisDwAbsenManualService::tanggalBelumTerjadi('2026-12-07', $sekarang))->toBeFalse()
        ->and(HrisDwAbsenManualService::tanggalBelumTerjadi('2026-12-06', $sekarang))->toBeFalse();
});

it('membaca hari ini menurut WIB, bukan UTC', function () {
    // 00:30 WIB on the 8th is still the 7th in UTC.
    $sekarang = CarbonImmutable::parse('2026-12-07 17:30:00', 'UTC');

    expect(HrisDwAbsenManualService::tanggalBelumTerjadi('2026-12-08', $sekarang))->toBeFalse()
        ->and(HrisDwAbsenManualService::tanggalBelumTerjadi('2026-12-09', $sekarang))->toBeTrue();
});
