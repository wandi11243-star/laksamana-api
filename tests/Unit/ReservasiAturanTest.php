<?php

use App\Modules\Reservasi\Services\ReservasiAturan as A;

/* Booking rules per day (owner, Dec 2026). 2026-12-26 is a Saturday. */

$aturan = [
    'batasJam' => ['aktif' => true, 'hari' => [6], 'tanggal' => ['2026-12-31'], 'jam' => '22:00'],
    'wajibDp' => ['aktif' => true, 'hari' => [6], 'tanggal' => ['2026-12-31']],
];
$dp = ['dpStatus' => 'Sudah', 'dpAmount' => 100000, 'dps' => [['amount' => 100000, 'proofData' => '@f:x']]];

it('closes the night from the set hour, past midnight included', function () use ($aturan) {
    expect(A::lewatBatas('2026-12-26', '21:55', $aturan))->toBeNull()
        ->and(A::lewatBatas('2026-12-26', '22:00', $aturan))->toBe('22:00')
        ->and(A::lewatBatas('2026-12-26', '23:30:00', $aturan))->toBe('22:00')
        ->and(A::lewatBatas('2026-12-27', '00:30', $aturan))->toBe('22:00')
        ->and(A::lewatBatas('2026-12-26', '00:30', $aturan))->toBeNull()
        ->and(A::lewatBatas('2026-12-27', '05:00', $aturan))->toBeNull()
        ->and(A::lewatBatas('2026-12-25', '23:00', $aturan))->toBeNull()
        ->and(A::lewatBatas('2026-12-31', '22:15', $aturan))->toBe('22:00');
});

it('is silent when switched off, missing or malformed', function () use ($aturan) {
    $mati = $aturan;
    $mati['batasJam']['aktif'] = $mati['wajibDp']['aktif'] = false;
    foreach ([$mati, null, [], ['batasJam' => 'x']] as $a) {
        expect(A::lewatBatas('2026-12-26', '23:00', $a))->toBeNull()->and(A::wajibDp('2026-12-26', '19:00', $a))->toBeFalse();
    }
    expect(A::lewatBatas('', '23:00', $aturan))->toBeNull()->and(A::lewatBatas('2026-12-26', '25:00', $aturan))->toBeNull();
});

it('wants the amount and the proof before a DP counts', function () use ($dp) {
    expect(A::dpLengkap($dp))->toBeTrue()
        ->and(A::dpLengkap(['dpStatus' => 'Belum'] + $dp))->toBeFalse()
        ->and(A::dpLengkap(['dpAmount' => 0, 'dps' => [['proofData' => '@f:x']]] + $dp))->toBeFalse()
        ->and(A::dpLengkap(['dps' => [['amount' => 100000]]] + $dp))->toBeFalse()
        ->and(A::dpLengkap(['dps' => [], 'dpProofData' => '@f:y'] + $dp))->toBeTrue();
});

it('refuses a booking without DP on such a day, and lets an admin pass with a reason', function () use ($aturan, $dp) {
    $row = ['id' => 'r1', 'date' => '2026-12-26', 'time' => '19:00', 'dpStatus' => 'Belum'];
    $periksa = fn (array $r, array $lama = [], bool $admin = false) => fn () => A::periksa($r, $lama, $aturan, $admin);
    expect($periksa($row))->toThrow(RuntimeException::class, 'wajib DP')
        ->and($periksa($row + ['tanpaDpAlasan' => 'Tamu owner']))->toThrow(RuntimeException::class, 'wajib DP')
        ->and($periksa($row, [], true))->toThrow(RuntimeException::class, 'tulis alasan')
        ->and($periksa($row + ['tanpaDpAlasan' => 'Tamu owner'], [], true))->not->toThrow(RuntimeException::class)
        ->and($periksa($dp + $row))->not->toThrow(RuntimeException::class)
        ->and($periksa(['date' => '2026-12-28'] + $row))->not->toThrow(RuntimeException::class);
});

it('leaves rows that stay put, VIP, seated walk-ins and payment-link bookings alone', function () use ($aturan) {
    $row = ['id' => 'r1', 'date' => '2026-12-26', 'time' => '23:00', 'dpStatus' => 'Belum'];
    $periksa = fn (array $r, array $lama = []) => fn () => A::periksa($r, $lama, $aturan, false);
    expect($periksa(['name' => 'baru'] + $row, $row))->not->toThrow(RuntimeException::class)
        ->and($periksa(['time' => '20:00'] + $row, $row))->not->toThrow(RuntimeException::class)
        ->and($periksa($row, ['date' => '2026-12-24'] + $row))->toThrow(RuntimeException::class, 'sebelum 22.00')
        ->and($periksa(['vip' => true] + $row))->not->toThrow(RuntimeException::class)
        ->and($periksa(['source' => 'Walk-in', 'status' => 'Datang'] + $row))->not->toThrow(RuntimeException::class);
    $chat = ['id' => 'wa-12-x', 'source' => 'whatsapp', 'time' => '19:00'] + $row;
    expect($periksa($chat))->not->toThrow(RuntimeException::class)
        ->and($periksa(['time' => '22:00'] + $chat))->toThrow(RuntimeException::class, 'sebelum 22.00');
});

it('rechecks the same slot after VIP is removed', function () use ($aturan) {
    foreach (['21:59' => 'wajib DP', '22:00' => 'sebelum 22.00'] as $time => $message) {
        $row = ['date' => '2026-12-26', 'time' => $time];
        $vip = ['vip' => true] + $row;
        expect(fn () => A::periksa($vip, [], $aturan, false))->not->toThrow(RuntimeException::class);
        expect(fn () => A::periksa($row, $vip, $aturan, false))->toThrow(RuntimeException::class, $message);
    }
});
