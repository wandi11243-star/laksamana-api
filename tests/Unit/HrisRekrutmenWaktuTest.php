<?php

use App\Modules\Hris\Services\HrisRekrutmenWaktu as W;

// WIB midnight = 17:00 UTC the day before.
$wib = fn (string $tgl, string $jam = '12:00') => (int) (new DateTimeImmutable("$tgl $jam:00", new DateTimeZone('Asia/Jakarta')))->format('U') * 1000;

it('counts WIB calendar days, not 24-hour blocks', function () use ($wib) {
    expect(W::hari($wib('2026-12-01', '23:50'), $wib('2026-12-02', '00:10')))->toBe(1)
        ->and(W::hari($wib('2026-12-01', '00:05'), $wib('2026-12-01', '23:55')))->toBe(0)
        ->and(W::hari($wib('2026-12-01'), $wib('2026-12-08')))->toBe(7)
        ->and(W::hari($wib('2026-12-08'), $wib('2026-12-01')))->toBe(0);
});

it('flags ok, last allowed day, and past the limit', function () {
    expect(W::statusSla(1, 3))->toBe('ok')
        ->and(W::statusSla(3, 3))->toBe('batas')
        ->and(W::statusSla(4, 3))->toBe('lewat');
});

it('reads stage limits and falls back to the defaults for bad values', function () {
    expect(W::batasHari(null))->toBe(W::BATAS_AWAL)
        ->and(W::batasHari(['BARU' => 2, 'DISARING' => 0, 'INTERVIEW' => 'x', 'DITAWARI' => 99]))
        ->toBe(['BARU' => 2, 'DISARING' => 2, 'INTERVIEW' => 4, 'DITAWARI' => 3]);
});

it('splits a request into approval wait, HR work and wait to start', function () use ($wib) {
    $l = W::lama($wib('2026-12-01'), $wib('2026-12-03'), $wib('2026-12-13'), $wib('2026-12-16'), $wib('2026-12-30'), 0, 21);
    expect($l)->toBe(['menunggu_persetujuan' => 2, 'proses_hr' => 10, 'menunggu_mulai' => 3,
        'total' => 15, 'target' => 21, 'lewat' => false, 'sisa' => 11, 'selesai' => true]);
});

it('keeps counting HR work while the request is open, and flags it past the target', function () use ($wib) {
    $l = W::lama($wib('2026-12-01'), $wib('2026-12-02'), null, null, $wib('2026-12-30'), 0, 21);
    expect($l['proses_hr'])->toBe(28)->and($l['lewat'])->toBeTrue()->and($l['selesai'])->toBeFalse()
        ->and($l['menunggu_mulai'])->toBe(0);
});

it('does not count paused days against HR', function () use ($wib) {
    $l = W::lama($wib('2026-12-01'), $wib('2026-12-02'), null, null, $wib('2026-12-30'), 10, 21);
    expect($l['proses_hr'])->toBe(18)->and($l['lewat'])->toBeFalse();
});

it('has no HR time before approval', function () use ($wib) {
    $l = W::lama($wib('2026-12-01'), null, null, null, $wib('2026-12-05'), 0, 21);
    expect($l['menunggu_persetujuan'])->toBe(4)->and($l['proses_hr'])->toBe(0)->and($l['lewat'])->toBeFalse();
});

it('reads the target per level and falls back to the defaults for bad values', function () {
    expect(W::targetLevel(null))->toBe(W::TARGET_LEVEL_AWAL)
        ->and(W::targetLevel(['CREW' => 10, 'STAFF' => 0, 'LEAD' => 'x', 'MANAGER' => 999]))
        ->toBe(['CREW' => 10, 'STAFF' => 21, 'LEAD' => 30, 'MANAGER' => 45]);
});

it('uses the level target, or the general one when the request has no level', function () {
    $peta = ['CREW' => 10, 'STAFF' => 20, 'LEAD' => 30, 'MANAGER' => 50];
    expect(W::targetUntuk('MANAGER', $peta, 21))->toBe(50)
        ->and(W::targetUntuk('CREW', null, 21))->toBe(14)
        ->and(W::targetUntuk(null, $peta, 21))->toBe(21)
        ->and(W::targetUntuk('DIREKTUR', $peta, 21))->toBe(21);
});
