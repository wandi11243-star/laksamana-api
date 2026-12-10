<?php

use App\Modules\Hris\Services\HrisAttendanceService;

/*
 * A punch needs a readable face: adaWajah() decides what counts as one.
 * No DB — runs in CI.
 */

it('counts a full numeric descriptor as a face', function () {
    expect(HrisAttendanceService::adaWajah(array_fill(0, 128, 0.1)))->toBeTrue()
        ->and(HrisAttendanceService::adaWajah(array_fill(0, 512, '0.2')))->toBeTrue();
});

it('refuses a missing, short or non-numeric descriptor', function () {
    expect(HrisAttendanceService::adaWajah(null))->toBeFalse()
        ->and(HrisAttendanceService::adaWajah([]))->toBeFalse()
        ->and(HrisAttendanceService::adaWajah(array_fill(0, 31, 0.1)))->toBeFalse()
        ->and(HrisAttendanceService::adaWajah(array_fill(0, 128, 'x')))->toBeFalse()
        ->and(HrisAttendanceService::adaWajah('0.1,0.2'))->toBeFalse();
});

it('is on by default outside the test suite', function () {
    $lama = getenv('HRIS_WAJAH_WAJIB_ABSEN');
    putenv('HRIS_WAJAH_WAJIB_ABSEN');
    unset($_ENV['HRIS_WAJAH_WAJIB_ABSEN'], $_SERVER['HRIS_WAJAH_WAJIB_ABSEN']);
    try {
        $config = require dirname(__DIR__, 2).'/config/hris.php';
        expect($config['wajah_wajib_absen'])->toBeTrue();
    } finally {
        if ($lama !== false) {
            putenv('HRIS_WAJAH_WAJIB_ABSEN='.$lama);
            $_ENV['HRIS_WAJAH_WAJIB_ABSEN'] = $_SERVER['HRIS_WAJAH_WAJIB_ABSEN'] = $lama;
        }
    }
});
