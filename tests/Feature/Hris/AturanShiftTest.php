<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisPengingatAbsen;
use App\Modules\Hris\Services\HrisShiftService;
use App\Modules\Hris\Services\KomponenKetepatan;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * Per-shift punch rules (owner, Dec 2026): each shift may carry its own late
 * tolerance, and a flexible shift (Office) accepts a MASUK outside its hours
 * without approval, counting the work hours from that MASUK; late needs a note.
 */

/** A 10:00–19:00 shift with the given rules, planted on 20 and 21 Oct 2026. */
function kantorUji(array $aturan = ['toleransi' => 9, 'fleksibel_menit' => 540]): string
{
    hrisSettings(['toleransiTelat' => 30]);
    hrisEnrolOnce('u-dwipa');
    $kode = app(HrisShiftService::class)->create(['nama' => 'Kantor Uji',
        'blok' => [['mulai' => '10:00', 'selesai' => '19:00']]] + $aturan, 'test')['kode'];
    foreach ([20, 21] as $d) {
        hrisPlantShift('u-dwipa', hrisDate(2026, 10, $d), $kode, '10:00', '19:00');
    }

    return $kode;
}

function absenUji(string $arah, int $h, int $mi, string $catatan = '', int $tgl = 20): array
{
    return app(HrisAttendanceService::class)->recordPunch(hrisMe('u-dwipa'),
        hrisWajahPunch('u-dwipa', $arah, $catatan === '' ? [] : ['alasan' => $catatan]),
        hrisMs(2026, 10, $tgl, $h, $mi))['punch'];
}

it('stores, returns and clears the rules of a shift over the API', function () {
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $url = '/api/v1/hris/kelola/shift';
    $jam = ['blok' => [['mulai' => '10:00', 'selesai' => '19:00']]];

    $d = test()->postJson($url, ['nama' => 'Kantor Uji', 'toleransi' => 0, 'fleksibel_menit' => 540] + $jam, $h)
        ->assertCreated()->json('data');
    expect($d)->toMatchArray(['toleransi' => 0, 'fleksibel_menit' => 540]);

    // An edit that does not mention the rules keeps them.
    expect(test()->patchJson("$url/{$d['kode']}", ['nama' => 'Kantor'], $h)->assertOk()->json('data'))
        ->toMatchArray(['nama' => 'Kantor', 'toleransi' => 0, 'fleksibel_menit' => 540]);
    expect(test()->patchJson("$url/{$d['kode']}", ['toleransi' => null, 'fleksibel_menit' => null], $h)->assertOk()->json('data'))
        ->toMatchArray(['toleransi' => null, 'fleksibel_menit' => null]);

    test()->patchJson("$url/{$d['kode']}", ['toleransi' => 121], $h)->assertStatus(422);
    test()->patchJson("$url/{$d['kode']}", ['fleksibel_menit' => 30], $h)->assertStatus(422);
    test()->patchJson("$url/OFF", ['toleransi' => 5], $h)->assertStatus(409);
});

it('refuses flexible hours on a block shift', function () {
    expect(fn () => app(HrisShiftService::class)->create(['nama' => 'Dua Blok', 'fleksibel_menit' => 540, 'blok' => [
        ['mulai' => '09:00', 'selesai' => '13:00'], ['mulai' => '16:00', 'selesai' => '22:00']]], 'test'))
        ->toThrow(HrisError::class, 'satu rentang');
});

it('uses the tolerance of the shift, and the general one when it has none', function () {
    kantorUji(['toleransi' => 0]);
    expect(absenUji('MASUK', 10, 12))->toMatchArray(['status' => 'VALID', 'telat_menit' => 12]);

    $polos = app(HrisShiftService::class)->create(['nama' => 'Polos Uji',
        'blok' => [['mulai' => '10:00', 'selesai' => '19:00']]], 'test')['kode'];
    hrisTutup('u-dwipa', hrisMs(2026, 10, 20, 10, 12));
    hrisPlantShift('u-dwipa', hrisDate(2026, 10, 21), $polos, '10:00', '19:00');
    expect(absenUji('MASUK', 10, 12, '', 21))->toMatchArray(['status' => 'VALID', 'telat_menit' => 0]);
});

it('keeps an old day on the tolerance it was recorded with', function () {
    $kode = kantorUji(['toleransi' => 15]);
    absenUji('MASUK', 10, 12);
    absenUji('PULANG', 19, 0);
    $skor = fn () => app(KomponenKetepatan::class)->hitung('u-dwipa', '2026-10')['detail'];
    expect($skor())->toBe(['tepat' => 1, 'dinilai' => 1]);

    app(HrisShiftService::class)->update($kode, ['toleransi' => 0], 'test');
    hrisSettings(['toleransiTelat' => 0]);
    expect($skor())->toBe(['tepat' => 1, 'dinilai' => 1]);
});

it('asks for a note when a flexible MASUK is late, then counts 9 hours from it without approval', function () {
    kantorUji();
    expect(fn () => absenUji('MASUK', 12, 0))->toThrow(HrisError::class, 'Tulis catatan dulu');

    $masuk = absenUji('MASUK', 12, 0, 'ketemu vendor dulu');
    expect($masuk)->toMatchArray(['status' => 'VALID', 'alasan_antrean' => [], 'alasan_kru' => 'ketemu vendor dulu',
        'telat_menit' => 0, 'target_menit' => 540, 'fleksibel_menit' => 540]);

    // 19:00 is the shift end, but only 7 of the 9 hours: early leave, and late again.
    expect(absenUji('PULANG', 19, 0))->toMatchArray(['status' => 'VALID', 'pulang_awal' => true, 'kurang_menit' => 120]);
    expect(HrisKetukan::query()->find($masuk['id'])->info['telat_menit'])->toBe(111);

    // The last PULANG wins: the full 9 hours clear both.
    expect(absenUji('PULANG', 21, 0))->toMatchArray(['status' => 'VALID', 'pulang_awal' => false, 'kurang_menit' => 0]);
    expect(HrisKetukan::query()->find($masuk['id'])->info['telat_menit'])->toBe(0)
        ->and(app(KomponenKetepatan::class)->hitung('u-dwipa', '2026-10')['detail'])->toBe(['tepat' => 1, 'dinilai' => 1]);
});

it('accepts a flexible MASUK far before and after the shift hours with a note', function (int $h, int $pulang) {
    kantorUji();
    expect(absenUji('MASUK', $h, 0, 'acara'))->toMatchArray(['status' => 'VALID', 'fleksibel_menit' => 540]);
    if ($pulang < 24) {
        expect(absenUji('PULANG', $pulang, 0))->toMatchArray(['status' => 'VALID', 'pulang_awal' => false]);
    }
})->with(['pagi sekali' => [6, 15], 'setelah jam selesai' => [20, 29]]);

it('counts an early flexible MASUK from itself without a note', function () {
    kantorUji();
    expect(absenUji('MASUK', 8, 0))->toMatchArray(['status' => 'VALID', 'telat_menit' => 0, 'fleksibel_menit' => 540]);
    expect(absenUji('PULANG', 16, 59))->toMatchArray(['pulang_awal' => true, 'kurang_menit' => 1]);
    expect(absenUji('PULANG', 17, 0))->toMatchArray(['status' => 'VALID', 'pulang_awal' => false, 'kurang_menit' => 0]);
});

it('refuses a flexible MASUK far before the shift without a note', function () {
    kantorUji();
    expect(fn () => absenUji('MASUK', 6, 0))->toThrow(HrisError::class, 'Tulis catatan dulu');
});

it('keeps the normal end for a flexible MASUK within the tolerance', function () {
    kantorUji();
    expect(absenUji('MASUK', 10, 9))->toMatchArray(['status' => 'VALID', 'telat_menit' => 0, 'fleksibel_menit' => null]);
    expect(absenUji('PULANG', 18, 59))->toMatchArray(['pulang_awal' => true, 'kurang_menit' => 1]);
    expect(absenUji('PULANG', 19, 0))->toMatchArray(['pulang_awal' => false]);
});

it('still queues a flexible MASUK outside the area', function () {
    kantorUji();
    app(HrisAttendanceService::class)->saveLocation(
        ['nama' => 'Outlet', 'lat' => -6.2, 'lng' => 106.8, 'radius' => 120, 'aktif' => true]);
    expect(absenUji('MASUK', 12, 0, 'di luar'))->toMatchArray(['status' => 'MENUNGGU', 'alasan_antrean' => ['LUAR_AREA']]);
});

it('shows the flexible goal on the punch screen', function () {
    $kode = kantorUji();
    $hari = hrisToday();
    [$y, $mo, $d] = array_map('intval', explode('-', $hari));
    hrisPlantShift('u-dwipa', $hari, $kode, '10:00', '19:00');
    app(HrisAttendanceService::class)->recordPunch(hrisMe('u-dwipa'),
        hrisWajahPunch('u-dwipa', 'MASUK', ['alasan' => 'acara']), hrisMs($y, $mo, $d, 12, 0));

    $layar = app(HrisAttendanceService::class)->meToday(hrisMe('u-dwipa'));
    expect($layar)->toMatchArray(['targetMenit' => 540, 'targetAsal' => 'FLEKSIBEL', 'bolehPulang' => '21:00'])
        ->and($layar['aturan']['toleransiTelat'])->toBe(9)
        ->and($layar['shift'])->toMatchArray(['toleransi' => 9, 'fleksibel_menit' => 540]);
});

it('reminds a flexible clock-out at the end of its own hours, not at the shift end', function () {
    config(['services.push.url' => 'https://push.test/push', 'services.push.key' => 'kunci-uji']);
    Http::fake(['push.test/*' => Http::response(['sent' => 1])]);
    app(HrisImporKaryawanService::class)->impor('test');
    kantorUji();
    absenUji('MASUK', 12, 0, 'acara');
    $pulang = fn () => Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/push/send')
        && in_array('u-dwipa', $r['userIds'], true) && $r['title'] === 'Jangan lupa absen pulang');

    $pengingat = app(HrisPengingatAbsen::class);
    $pengingat->jalankan(hrisMs(2026, 10, 20, 19, 5));
    expect($pulang())->toHaveCount(0);
    $pengingat->jalankan(hrisMs(2026, 10, 20, 21, 5));
    $pengingat->jalankan(hrisMs(2026, 10, 20, 21, 10));
    expect($pulang())->toHaveCount(1)
        ->and($pulang()->first()[0]['body'])->toContain('21:00');
});

it('applies the shift rules to approved corrections', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    $kode = kantorUji();
    $tgl = date('Y-m-d', strtotime(hrisToday().' -1 day'));
    hrisPlantShift('u-yuzaalfarel', $tgl, $kode, '10:00', '19:00');
    $svc = app(HrisKoreksiAbsenService::class);
    hrisMakeHr('u-admin');
    foreach ([['MASUK', '12:00'], ['PULANG', '20:00']] as [$arah, $jam]) {
        $r = $svc->ajukan(hrisMe('u-yuzaalfarel'), ['tanggal_kerja' => $tgl, 'arah' => $arah, 'jam' => $jam,
            'alasan' => 'ketemu vendor', 'idempotency_key' => 'k-'.$arah]);
        $svc->putuskan(hrisMe('u-admin'), $r['id'], ['status' => 'DISETUJUI', 'berubah' => $r['berubah']]);
        $info[$arah] = HrisKetukan::query()->where('user_id', 'u-yuzaalfarel')->where('tanggal_kerja', $tgl)
            ->where('arah', $arah)->firstOrFail()->info;
    }

    expect($info['MASUK'])->toMatchArray(['telat_menit' => 0, 'fleksibel_menit' => 540, 'toleransi_menit' => 9])
        // 8 of the 9 hours: one hour short.
        ->and($info['PULANG'])->toMatchArray(['pulang_awal' => true, 'kurang_menit' => 60, 'target_menit' => 540]);
});
