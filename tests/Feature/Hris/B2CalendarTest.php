<?php

use App\Modules\Hris\Models\HrisKalender;
use App\Modules\Hris\Services\HrisAttendanceService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * Holiday calendar (L8): HR CRUD + file/paste import; reads open to crew.
 * A public holiday never queues a punch (only the person's own day off
 * does); the last test pins that.
 */

it('manages the calendar as HR', function () {
    hrisMakeHr('u-admin');
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->getJson('/api/v1/hris/calendar', $h)->assertOk()->assertJsonPath('data', []);

    $id = test()->postJson('/api/v1/hris/calendar',
        ['tanggal' => '2026-12-25', 'nama' => 'Natal', 'jenis' => 'NASIONAL'], $h)
        ->assertCreated()->json('data.id');
    expect(HrisKalender::query()->find($id))->not->toBeNull();

    // The same date twice is refused, not duplicated.
    test()->postJson('/api/v1/hris/calendar', ['tanggal' => '2026-12-25', 'nama' => 'Natal 2'], $h)
        ->assertStatus(422);
    test()->postJson('/api/v1/hris/calendar', ['tanggal' => '2026-12-26', 'nama' => 'X', 'jenis' => 'SESAAT'], $h)
        ->assertStatus(422);

    $list = test()->getJson('/api/v1/hris/calendar?dari=2026-12-01&sampai=2026-12-31', $h)->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['tanggal'])->toBe('2026-12-25');

    test()->deleteJson("/api/v1/hris/calendar/{$id}", [], $h)->assertOk();
    test()->deleteJson("/api/v1/hris/calendar/{$id}", [], $h)->assertStatus(404);
});

it('keeps crew out of calendar writes', function () {
    hrisHoliday('2026-12-25');
    $t = hrisToken('u-dwipa');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->getJson('/api/v1/hris/calendar', $h)->assertOk();
    test()->postJson('/api/v1/hris/calendar', ['tanggal' => '2026-12-26', 'nama' => 'X'], $h)->assertStatus(403);
    test()->postJson('/api/v1/hris/calendar/import', ['libur' => []], $h)->assertStatus(403);
});

it('imports pasted rows idempotently', function () {
    hrisMakeHr('u-admin');
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];
    $body = ['libur' => [
        ['tanggal' => '2026-12-25', 'nama' => 'Natal'],
        ['tanggal' => '2026-12-26', 'nama' => 'Cuti bersama', 'jenis' => 'PERUSAHAAN'],
        ['tanggal' => 'salah', 'nama' => 'Dilewat'],
    ]];

    $satu = test()->postJson('/api/v1/hris/calendar/import', $body, $h)->assertOk()->json('data');
    expect($satu)->toMatchArray(['dibuat' => 2, 'diperbarui' => 0]);
    $dua = test()->postJson('/api/v1/hris/calendar/import', $body, $h)->assertOk()->json('data');
    expect($dua)->toMatchArray(['dibuat' => 0, 'diperbarui' => 2]);
});

it('imports an uploaded CSV file', function () {
    hrisMakeHr('u-admin');
    $t = hrisToken('u-admin');
    $csv = "tanggal,nama,jenis\n2027-01-01,Tahun Baru,NASIONAL\n2027-03-17,Hari Raya,\n";
    $file = UploadedFile::fake()->createWithContent('libur.csv', $csv);

    $r = test()->post('/api/v1/hris/calendar/import', ['file' => $file],
        ['Authorization' => 'Bearer '.$t])->assertOk()->json('data');
    expect($r)->toMatchArray(['dibuat' => 2, 'diperbarui' => 0]);
});

it('does not queue scheduled work on a public holiday', function () {
    // Crew routinely work on holidays: the punch is VALID and earns PH (L3)
    // instead of waiting for an HR decision.
    hrisSettings(['tanpaShiftBoleh' => false]);
    hrisEnrolOnce('u-dwipa');
    $tgl = hrisDate(2026, 12, 25);
    hrisHoliday($tgl, 'Natal');
    hrisPlantShift('u-dwipa', $tgl, 'PAGI', '08:00', '17:00');

    $out = app(HrisAttendanceService::class)->recordPunch(hrisMe('u-dwipa'),
        hrisWajahPunch('u-dwipa', 'MASUK'), hrisMs(2026, 12, 25, 9, 0));

    expect($out['punch'])->toMatchArray(['status' => 'VALID', 'alasan_antrean' => []]);
    hrisClearShift('u-dwipa', $tgl);
});

it('accepts CUTI_BERSAMA and its spelling variants, and rejects unknown jenis', function () {
    hrisMakeHr('u-admin');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    $id = test()->postJson('/api/v1/hris/calendar',
        ['tanggal' => '2027-03-30', 'nama' => 'Cuti bersama Lebaran', 'jenis' => 'CUTI_BERSAMA'], $h)
        ->assertCreated()->json('data.id');
    expect(HrisKalender::query()->find($id)->jenis)->toBe('CUTI_BERSAMA');

    test()->postJson('/api/v1/hris/calendar',
        ['tanggal' => '2027-03-31', 'nama' => 'Cuti bersama 2', 'jenis' => 'cuti bersama'], $h)->assertCreated();
    expect(HrisKalender::query()->where('tanggal', '2027-03-31')->first()->jenis)->toBe('CUTI_BERSAMA');

    test()->postJson('/api/v1/hris/calendar',
        ['tanggal' => '2027-04-01', 'nama' => 'X', 'jenis' => 'SESAAT'], $h)
        ->assertStatus(422)
        ->assertJsonPath('error.message', 'Jenis libur harus NASIONAL, PERUSAHAAN, atau CUTI_BERSAMA.');

    // The listing passes jenis through unchanged for the web label.
    $list = test()->getJson('/api/v1/hris/calendar?dari=2027-03-01&sampai=2027-03-31', $h)->assertOk()->json('data');
    expect(collect($list)->pluck('jenis')->unique()->all())->toBe(['CUTI_BERSAMA']);
});

it('imports CUTI_BERSAMA rows from JSON and CSV with case and space variants', function () {
    hrisMakeHr('u-admin');
    $t = hrisToken('u-admin');
    $h = ['Authorization' => 'Bearer '.$t];

    test()->postJson('/api/v1/hris/calendar/import', ['libur' => [
        ['tanggal' => '2027-03-30', 'nama' => 'A', 'jenis' => 'CUTI BERSAMA'],
        ['tanggal' => '2027-03-31', 'nama' => 'B', 'jenis' => 'Cuti_Bersama'],
        ['tanggal' => '2027-04-01', 'nama' => 'C', 'jenis' => ' perusahaan '],
        ['tanggal' => '2027-04-02', 'nama' => 'D', 'jenis' => 'ngawur'],
    ]], $h)->assertOk();
    $jenis = HrisKalender::query()->orderBy('tanggal')->pluck('jenis')->all();
    expect($jenis)->toBe(['CUTI_BERSAMA', 'CUTI_BERSAMA', 'PERUSAHAAN', 'NASIONAL']);

    $csv = "tanggal,nama,jenis\n2027-03-30,Cuti bersama,cuti bersama\n";
    test()->post('/api/v1/hris/calendar/import',
        ['file' => UploadedFile::fake()->createWithContent('libur.csv', $csv)], ['Authorization' => 'Bearer '.$t])
        ->assertOk()->assertJsonPath('data.diperbarui', 1);
    expect(HrisKalender::query()->where('tanggal', '2027-03-30')->first()->jenis)->toBe('CUTI_BERSAMA');
});
