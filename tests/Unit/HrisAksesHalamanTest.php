<?php

use App\Modules\Hris\Services\HrisAksesHalaman;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Storage;

// Boots the app for the Storage and Cache facades only; no database.
uses(TestCase::class);

beforeEach(fn () => Storage::fake('local'));

it('closes and reopens one page per person', function () {
    $akses = new HrisAksesHalaman;
    expect($akses->ditutup('u-1'))->toBe([]);

    $akses->atur('u-1', '/riwayat', false);
    $akses->atur('u-1', '/absen', false);
    $akses->atur('u-1', '/absen', false);
    $akses->atur('dw:DW1', '/upah-saya', false);

    expect($akses->ditutup('u-1'))->toBe(['/absen', '/riwayat'])
        ->and($akses->ditutup('dw:DW1'))->toBe(['/upah-saya'])
        ->and($akses->ditutup('u-2'))->toBe([]);

    $akses->atur('u-1', '/absen', true);
    $akses->atur('u-1', '/riwayat', true);

    expect($akses->ditutup('u-1'))->toBe([])
        ->and(array_keys($akses->semua()))->toBe(['dw:DW1']);
});

it('accepts app paths only', function (string $halaman, bool $sah) {
    expect(preg_match(HrisAksesHalaman::POLA_HALAMAN, $halaman) === 1)->toBe($sah);
})->with([
    ['/kelola', true],
    ['/kelola/payroll/run', true],
    ['/jadwal-saya', true],
    ['kelola', false],
    ['/', false],
    ['/kelola?x=1', false],
    ['https://contoh.test/kelola', false],
    ['/kelola/../masuk', false],
]);
