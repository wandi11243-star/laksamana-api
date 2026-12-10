<?php

declare(strict_types=1);

use App\Modules\Hris\Services\HrisUpahHarianService as U;

it('menyembunyikan upah shift baru sampai disetujui HR', function () {
    expect(U::upahTerlihat('2026-12-10', false, null))->toBeFalse()
        ->and(U::upahTerlihat('2026-12-10', false, ['at' => 1, 'oleh' => 'HRD']))->toBeTrue();
});

it('minggu yang sudah ditandai lunas selalu terlihat', function () {
    expect(U::upahTerlihat('2026-12-10', true, null))->toBeTrue();
});

it('shift sebelum persetujuan per shift dimulai tetap terlihat', function () {
    expect(U::upahTerlihat('2026-12-06', false, null))->toBeTrue()
        ->and(U::upahTerlihat(U::UPAH_SETUJU_MULAI, false, null))->toBeFalse()
        ->and(U::upahTerlihat('', false, null))->toBeFalse();
});

it('membaca tanda setuju dari blob pengaturan', function () {
    $blob = ['a1' => ['at' => 5, 'oleh' => 'Rizki', 'tgl' => '2026-12-10'], 'rusak' => 'x'];
    expect(U::setujuDari($blob, 'a1'))->toBe(['at' => 5, 'oleh' => 'Rizki'])
        ->and(U::setujuDari($blob, 'rusak'))->toBeNull()
        ->and(U::setujuDari($blob, 'tidak-ada'))->toBeNull();
});
