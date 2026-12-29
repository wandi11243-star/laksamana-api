<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisShiftService;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * Forgotten clock-out: an earlier work date with a MASUK and no PULANG locks
 * the next MASUK until a PULANG correction is submitted (koreksiMaksHari
 * window). Also: a PULANG decided by HR is final for the crew, and a
 * DITOLAK MASUK can be retried.
 */

/** Epoch ms of today's WIB date shifted by $offset days at h:mi (real calendar, for the koreksi window). */
function lpMs(int $offset, int $h, int $mi = 0): int
{
    $d = strtotime(hrisToday().' '.($offset >= 0 ? '+' : '').$offset.' days');

    return hrisMs((int) date('Y', $d), (int) date('n', $d), (int) date('j', $d), $h, $mi);
}

function lpTgl(int $offset): string
{
    return date('Y-m-d', strtotime(hrisToday().' '.($offset >= 0 ? '+' : '').$offset.' days'));
}

function lpPunch(string $arah, int $ms, array $extra = []): array
{
    return hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel', $arah, $extra), $ms);
}

function lpKoreksi(string $tgl, string $kunci = 'lp-1'): array
{
    app(HrisImporKaryawanService::class)->impor('test');

    return app(HrisKoreksiAbsenService::class)->ajukan(hrisMe('u-yuzaalfarel'),
        ['tanggal_kerja' => $tgl, 'arah' => 'PULANG', 'jam' => '18:00',
            'alasan' => 'Lupa clock-out uji', 'idempotency_key' => $kunci]);
}

function lpSiap(): void
{
    hrisSettings(['tanpaShiftBoleh' => true]);
    hrisEnrolOnce('u-yuzaalfarel');
}

it('blocks MASUK with belum_pulang while an earlier date has no PULANG', function () {
    lpSiap();
    lpPunch('MASUK', lpMs(-1, 9));

    $e = hrisError(fn () => lpPunch('MASUK', lpMs(0, 9)));

    expect($e->errorCode)->toBe('belum_pulang')->and($e->status)->toBe(409)
        ->and($e->getMessage())->toStartWith('Kamu belum absen pulang untuk ')
        ->and($e->getMessage())->toEndWith('(masuk 09:00). Absen pulang dulu sebelum absen masuk.')
        ->and($e->details)->toMatchArray(['tanggal_kerja' => lpTgl(-1), 'blok' => 1,
            'masuk_jam' => '09:00', 'masuk_waktu' => lpMs(-1, 9), 'perlu_koreksi' => true])
        ->and(HrisKetukan::query()->where('user_id', 'u-yuzaalfarel')->where('arah', 'MASUK')->count())->toBe(1);
});

it('unlocks MASUK once a PULANG correction is submitted', function () {
    lpSiap();
    lpPunch('MASUK', lpMs(-1, 9));
    $k = lpKoreksi(lpTgl(-1));
    expect($k['status'])->toBe('MENUNGGU');

    expect(lpPunch('MASUK', lpMs(0, 9))['punch']['tanggal_kerja'])->toBe(lpTgl(0));
});

it('blocks again when the correction was rejected', function () {
    lpSiap();
    lpPunch('MASUK', lpMs(-1, 9));
    $k = lpKoreksi(lpTgl(-1));
    HrisKoreksiAbsen::query()->whereKey($k['id'])->update(['status' => HrisKoreksiAbsen::DITOLAK]);

    expect(hrisError(fn () => lpPunch('MASUK', lpMs(0, 9)))->errorCode)->toBe('belum_pulang');
});

it('ignores an open date older than koreksiMaksHari', function () {
    lpSiap();
    lpPunch('MASUK', lpMs(-10, 9));

    expect(lpPunch('MASUK', lpMs(0, 9))['duplikat'])->toBeFalse();

    // The same window follows the setting: 3 days hides a 5-day-old date, 7 shows it.
    hrisSettings(['tanpaShiftBoleh' => true, 'koreksiMaksHari' => 7]);
    $now = lpMs(0, 9);
    HrisKetukan::query()->where('user_id', 'u-yuzaalfarel')->delete();
    lpPunch('MASUK', lpMs(-5, 9));
    expect(app(HrisAttendanceService::class)->masukTerbuka('u-yuzaalfarel', lpTgl(0), $now))->not->toBeNull();
    hrisSettings(['tanpaShiftBoleh' => true, 'koreksiMaksHari' => 3]);
    expect(app(HrisAttendanceService::class)->masukTerbuka('u-yuzaalfarel', lpTgl(0), $now))->toBeNull();
});

it('is not blocked by a rejected MASUK', function () {
    lpSiap();
    $m = lpPunch('MASUK', lpMs(-1, 9))['punch'];
    HrisKetukan::query()->whereKey($m['id'])->update(['status' => 'DITOLAK']);

    expect(lpPunch('MASUK', lpMs(0, 9))['duplikat'])->toBeFalse();
});

it('attributes a MASUK before 12:00 to yesterday overnight shift without blocking', function () {
    lpSiap();
    hrisPlantShift('u-yuzaalfarel', lpTgl(-1), 'MALAM', '22:00', '06:00');

    $p = lpPunch('MASUK', lpMs(0, 1, 0))['punch'];

    expect($p['tanggal_kerja'])->toBe(lpTgl(-1));
});

it('lets block 2 of a split shift in while block 1 of the same date is open', function () {
    lpSiap();
    app(HrisShiftService::class)->update('SPLIT', ['blok' => [
        ['mulai' => '11:00', 'selesai' => '15:00'], ['mulai' => '18:00', 'selesai' => '23:00']]], 'test');
    hrisPlantShift('u-yuzaalfarel', lpTgl(-1), 'SPLIT', '11:00', '23:00');
    lpPunch('MASUK', lpMs(-1, 11));

    $b2 = lpPunch('MASUK', lpMs(-1, 18, 5))['punch'];

    expect($b2)->toMatchArray(['blok' => 2, 'tanggal_kerja' => lpTgl(-1)]);
});

it('reports the OLDEST open date in sisaKemarin', function () {
    lpSiap();
    lpPunch('MASUK', lpMs(-2, 9));
    lpKoreksi(lpTgl(-2));
    // Next day is worked and closed normally while the first correction is pending.
    lpPunch('MASUK', lpMs(-1, 9));
    lpPunch('PULANG', lpMs(-1, 18));
    HrisKoreksiAbsen::query()->where('user_id', 'u-yuzaalfarel')->update(['status' => HrisKoreksiAbsen::DITOLAK]);

    $s = app(HrisAttendanceService::class)->meToday(hrisMe('u-yuzaalfarel'))['sisaKemarin'];

    expect($s)->toMatchArray(['tanggal_kerja' => lpTgl(-2), 'arah' => 'PULANG', 'blok' => 1,
        'masuk_jam' => '09:00', 'masuk_waktu' => lpMs(-2, 9), 'perlu_koreksi' => true]);
});

it('sets perlu_koreksi false only while a normal PULANG would still pair in time', function () {
    lpSiap();
    $svc = app(HrisAttendanceService::class);
    hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel'), hrisMs(2026, 10, 20, 9, 0));

    // 09:00 + 540 min = 18:00; 180 min of tolerance -> 21:00.
    expect($svc->masukTerbuka('u-yuzaalfarel', '2026-10-21', hrisMs(2026, 10, 20, 20, 0))['perlu_koreksi'])->toBeFalse()
        ->and($svc->masukTerbuka('u-yuzaalfarel', '2026-10-21', hrisMs(2026, 10, 20, 21, 30))['perlu_koreksi'])->toBeTrue()
        ->and($svc->masukTerbuka('u-yuzaalfarel', '2026-10-21', hrisMs(2026, 10, 21, 3, 30))['perlu_koreksi'])->toBeTrue();
});

it('keeps an undecided PULANG overwritable but final once HR decided it', function () {
    hrisSettings(['tanpaShiftBoleh' => false]);
    hrisEnrolOnce('u-yuzaalfarel');
    hrisClearDefaultShift('u-yuzaalfarel');
    hrisClearShift('u-yuzaalfarel', hrisDate(2026, 10, 20));
    $svc = app(HrisAttendanceService::class);
    $alasan = ['alasan' => 'uji tanpa shift'];

    hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel', 'MASUK', $alasan), hrisMs(2026, 10, 20, 9, 0));
    $satu = hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel', 'PULANG', $alasan), hrisMs(2026, 10, 20, 17, 0))['punch'];
    expect($satu['status'])->toBe('MENUNGGU');

    $dua = hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel', 'PULANG', $alasan), hrisMs(2026, 10, 20, 17, 30))['punch'];
    expect($dua['id'])->toBe($satu['id'])->and($dua['waktu'])->toBe(hrisMs(2026, 10, 20, 17, 30));

    $svc->decide($satu['id'], 'VALID', 'ok', 'HR Uji', (int) HrisKetukan::query()->find($satu['id'])->version);

    $e = hrisError(fn () => hrisPunch(hrisMe('u-yuzaalfarel'), hrisWajahPunch('u-yuzaalfarel', 'PULANG', $alasan + ['foto' => hrisFoto()]),
        hrisMs(2026, 10, 20, 18, 0)));
    expect($e->errorCode)->toBe('sudah_diputus')->and($e->status)->toBe(409)
        ->and($e->getMessage())->toBe('Clock out tanggal ini sudah diputus HR. Ajukan koreksi absen kalau perlu diubah.')
        ->and(HrisKetukan::query()->find($satu['id'])->waktu)->toBe(hrisMs(2026, 10, 20, 17, 30))
        ->and(Storage::disk('local')->allFiles('hris-faces'))->toHaveCount(1); // enrolment photo only
});

it('retries a rejected MASUK in place', function () {
    lpSiap();
    $a = lpPunch('MASUK', hrisMs(2026, 10, 22, 9, 0), ['foto' => hrisFoto()])['punch'];
    $lama = HrisKetukan::query()->find($a['id'])->foto_path;
    HrisKetukan::query()->whereKey($a['id'])->update(['status' => 'DITOLAK',
        'diputus_oleh' => 'HR Uji', 'diputus_at' => 1, 'nota' => 'foto buram']);

    $b = lpPunch('MASUK', hrisMs(2026, 10, 22, 9, 30), ['foto' => hrisFoto()]);

    $row = HrisKetukan::query()->find($b['punch']['id']);
    expect($b['duplikat'])->toBeFalse()
        ->and($row->status)->toBe('VALID')->and($row->waktu)->toBe(hrisMs(2026, 10, 22, 9, 30))
        ->and($row->diputus_oleh)->toBe('')->and((int) $row->diputus_at)->toBe(0)->and($row->nota)->toBe('')
        ->and($row->foto_path)->not->toBe($lama)
        ->and(HrisKetukan::query()->where('user_id', 'u-yuzaalfarel')->where('arah', 'MASUK')
            ->where('tanggal_kerja', hrisDate(2026, 10, 22))->count())->toBe(1);
    Storage::disk('local')->assertMissing('hris-faces/'.$lama);

    // A live (non-rejected) MASUK is still a duplicate.
    expect(lpPunch('MASUK', hrisMs(2026, 10, 22, 9, 45))['duplikat'])->toBeTrue();
});

it('holds clock-in for an open split block 1 even when block 2 is closed', function () {
    lpSiap();
    app(HrisShiftService::class)->update('SPLIT', ['blok' => [
        ['mulai' => '11:00', 'selesai' => '15:00'], ['mulai' => '18:00', 'selesai' => '23:00']]], 'test');
    hrisPlantShift('u-yuzaalfarel', lpTgl(-1), 'SPLIT', '11:00', '23:00');
    lpPunch('MASUK', lpMs(-1, 11));
    lpPunch('MASUK', lpMs(-1, 18, 5));
    lpPunch('PULANG', lpMs(-1, 23, 0));

    $e = hrisError(fn () => lpPunch('MASUK', lpMs(0, 11)));

    expect($e->errorCode)->toBe('belum_pulang')->and($e->status)->toBe(409)
        ->and($e->details)->toMatchArray(['tanggal_kerja' => lpTgl(-1), 'blok' => 1]);
});
