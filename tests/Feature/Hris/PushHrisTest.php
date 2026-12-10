<?php

use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisPengingatAbsen;
use App\Modules\Hris\Services\HrisPush;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * Push to the HRIS app (owner request, Dec 2026): a decided request, a
 * changed roster and the clock-in/clock-out reminders, all sent to the
 * push service with app 'hris'.
 */

beforeEach(function () {
    config(['services.push.url' => 'https://push.test/push', 'services.push.key' => 'kunci-uji']);
    Http::fake(['push.test/*' => Http::response(['sent' => 1])]);
    app(HrisImporKaryawanService::class)->impor('test');
});

/** @return array<int,array<string,mixed>> bodies sent to /push/send for this user */
function pushUntuk(string $uid): array
{
    return Http::recorded()
        ->filter(fn ($p) => $p[0]->url() === 'https://push.test/push/send' && in_array($uid, $p[0]['userIds'], true))
        ->map(fn ($p) => $p[0]->data())->values()->all();
}

it('pushes an approved attendance correction to its owner on the HRIS app', function () {
    $tgl = date('Y-m-d', strtotime(hrisToday().' -1 day'));
    $r = app(HrisKoreksiAbsenService::class)->ajukan(hrisMe('u-yuzaalfarel'),
        ['tanggal_kerja' => $tgl, 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out', 'idempotency_key' => 'k-push']);
    hrisMakeHr('u-admin');

    test()->postJson("/api/v1/hris/kelola/koreksi-absen/{$r['id']}/putuskan",
        ['status' => 'DISETUJUI', 'berubah' => $r['berubah']],
        ['Authorization' => 'Bearer '.hrisToken('u-admin')])->assertOk();

    $push = pushUntuk('u-yuzaalfarel');
    expect($push)->toHaveCount(1)
        ->and($push[0]['title'])->toBe('Koreksi absen disetujui')
        ->and($push[0]['body'])->toContain('Absen pulang')->toContain('18:05')
        ->and($push[0]['url'])->toBe('/pengajuan/saya')
        ->and($push[0]['app'])->toBe('hris');
    Http::assertSent(fn (Request $q) => $q->hasHeader('x-push-key', 'kunci-uji'));
});

it('pushes a changed roster day to the crew member', function () {
    $d = date('Y-m-d', strtotime(hrisToday().' +9 days'));

    test()->putJson('/api/v1/hris/roster', ['isi' => [['u' => 'u-yuzaalfarel', 'd' => $d, 't' => 'PAGI']], 'hapus' => []],
        ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertOk();

    $push = pushUntuk('u-yuzaalfarel');
    expect($push)->toHaveCount(1)
        ->and($push[0]['title'])->toBe('Jadwal kamu diperbarui')
        ->and($push[0]['body'])->toContain(HrisPush::tgl($d))
        ->and($push[0]['url'])->toBe('/jadwal');
});

it('reminds to clock in 15 minutes before the shift, once', function () {
    $hari = hrisToday();
    hrisPlantShift('u-yuzaalfarel', $hari, 'PAGI', '08:00', '17:00');
    [$y, $mo, $d] = array_map('intval', explode('-', $hari));
    $pengingat = app(HrisPengingatAbsen::class);

    $pengingat->jalankan(hrisMs($y, $mo, $d, 7, 40));
    expect(pushUntuk('u-yuzaalfarel'))->toBe([]);

    $pengingat->jalankan(hrisMs($y, $mo, $d, 7, 50));
    $pengingat->jalankan(hrisMs($y, $mo, $d, 7, 55));
    $push = pushUntuk('u-yuzaalfarel');
    expect($push)->toHaveCount(1)
        ->and($push[0]['title'])->toBe('Shift mulai 08:00')
        ->and($push[0]['body'])->toContain('10 menit lagi')
        ->and($push[0]['app'])->toBe('hris');

    // Never clocked in: no clock-out reminder after the shift.
    $pengingat->jalankan(hrisMs($y, $mo, $d, 17, 5));
    expect(pushUntuk('u-yuzaalfarel'))->toHaveCount(1);
});
