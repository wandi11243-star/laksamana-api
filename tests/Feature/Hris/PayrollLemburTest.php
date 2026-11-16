<?php

use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Services\HrisCalendarService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisJabatanService;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisLemburService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/helpers.php';

/*
 * Overtime (Task 3): crew file with mandatory pra-setuju, jabatan
 * eligibility, per-day cap and red-date dispensation from pengaturan
 * (Task 2 owns the numbers); kepala decides first, HR second. The
 * calendar month is the run month; a locked run blocks filing. One
 * Sanctum identity per test (the guard caches its user).
 */

function lemburSiap(array $atur = []): string
{
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    app(HrisPayrollStrukturService::class)->simpanPengaturan([
        'tarifLemburJam' => 15000, 'maksLemburJamHari' => 4,
        'jabatanEligible' => [],
    ] + $atur, 'test');

    return $crew;
}

function lemburCrew(string $uid): array
{
    return ['Authorization' => 'Bearer '.hrisToken($uid)];
}

function lemburHead(): array
{
    return ['Authorization' => 'Bearer '.hrisToken('u-arif')];
}

function lemburHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

function lemburAjukan(string $uid, array $over = []): HrisLembur
{
    return app(HrisLemburService::class)->create(hrisMe($uid), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true,
    ] + $over);
}

function lemburJabatan(string $crew, string $nama = 'Barista Uji'): string
{
    $jab = app(HrisJabatanService::class)->create(
        ['nama' => $nama, 'level_id' => HrisJabatanLevel::query()->where('urutan', 2)->value('id')], 'test');
    app(HrisKaryawanService::class)->update($crew, ['jabatan_id' => $jab->id], 'test');

    return $nama;
}

it('tanpa pra-setuju ditolak 422; >4 jam ditolak', function () {
    $crew = lemburSiap();
    $h = lemburCrew($crew);

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Kebut event malam'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '23:00',
            'alasan' => 'Kebut event malam', 'pra_setuju' => true], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('kru mengajukan lalu kepala meneruskan ke HR', function () {
    $crew = lemburSiap();
    // Filed through the service: this test's single HTTP identity is the head.
    $row = lemburAjukan($crew, ['idempotency_key' => 'lembur-1']);

    $k = lemburHead();
    $r = test()->postJson("/api/v1/hris/lembur/{$row->id}/kepala",
        ['status' => 'DISETUJUI', 'nota' => 'ok'], $k)->assertOk()->json('data');
    expect($r)->toMatchArray(['status' => 'MENUNGGU_HR', 'jam' => 2.0,
        'nominal' => 30000, 'bulan_run' => '2026-11']);
});

it('HR mengesahkan lembur menjadi DISETUJUI', function () {
    $crew = lemburSiap();
    $row = lemburAjukan($crew);
    app(HrisLemburService::class)->putuskanKepala(hrisMe('u-arif'), $row, 'DISETUJUI', 'ok');

    $h = lemburHr();
    $r = test()->postJson("/api/v1/hris/lembur/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], $h)->assertOk()->json('data');
    expect($r['status'])->toBe('DISETUJUI');

    // Settled rows leave the queue: deciding again is a 409.
    test()->postJson("/api/v1/hris/lembur/{$row->id}/hr",
        ['status' => 'DISETUJUI', 'nota' => 'acc'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
});

it('memutar idempotency key: tayang ulang 200, bentrok 409', function () {
    $crew = lemburSiap();
    $h = lemburCrew($crew);
    $badan = ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true, 'idempotency_key' => 'sama-1'];

    $satu = test()->postJson('/api/v1/hris/lembur', $badan, $h)->assertCreated()->json('data');
    $dua = test()->postJson('/api/v1/hris/lembur', $badan, $h)->assertOk()->json('data');
    expect($dua['id'])->toBe($satu['id']);

    test()->postJson('/api/v1/hris/lembur',
        array_merge($badan, ['selesai' => '21:00']), $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_bentrok');
});

it('tanggal merah wajib dispensasi', function () {
    $crew = lemburSiap();
    hrisHoliday('2026-11-10', 'Libur uji');
    $h = lemburCrew($crew);

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-10', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Event spesial', 'pra_setuju' => true], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-10', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Event spesial', 'pra_setuju' => true, 'dispensasi' => true], $h)
        ->assertCreated()->assertJsonPath('data.status', 'MENUNGGU_KEPALA');
});

it('jabatan di luar daftar eligible ditolak', function () {
    $crew = lemburSiap();
    $nama = lemburJabatan($crew);
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['jabatanEligible' => ['Manager Area']], 'test');
    $h = lemburCrew($crew);

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Kebut event malam', 'pra_setuju' => true], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'jabatan_tidak_eligible');

    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['jabatanEligible' => [$nama]], 'test');
    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Kebut event malam', 'pra_setuju' => true], $h)
        ->assertCreated();
});

it('run terkunci memblokir pengajuan baru', function () {
    $crew = lemburSiap();
    HrisPayrollRun::query()->create(['bulan' => '2026-11', 'status' => 'TERKUNCI']);
    $h = lemburCrew($crew);

    test()->postJson('/api/v1/hris/lembur',
        ['tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
            'alasan' => 'Kebut event malam', 'pra_setuju' => true], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
});

it('galat DB saat cek run propagate, bukan lolos diam-diam', function () {
    lemburSiap();
    $cek = new ReflectionMethod(app(HrisLemburService::class), 'pastikanRunTerbuka');
    $cek->setAccessible(true);

    $conn = (new HrisPayrollRun)->getConnectionName() ?? 'core';
    $asli = config("database.connections.{$conn}.database");
    config(["database.connections.{$conn}.database" => 'db_tidak_ada_uji_propagate']);
    DB::purge($conn);
    try {
        expect(fn () => $cek->invoke(app(HrisLemburService::class), '2026-11-05', '2026-11'))
            ->toThrow(QueryException::class);
    } finally {
        config(["database.connections.{$conn}.database" => $asli]);
        DB::purge($conn);
    }
});

// ------------------------------------------------------------- list reads

function lemburPada(string $uid, string $tanggal): HrisLembur
{
    return app(HrisLemburService::class)->create(hrisMe($uid), [
        'tanggal' => $tanggal, 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true,
    ]);
}

it('lists own overtime under saya, newest first, narrowed by run month', function () {
    $crew = lemburSiap();
    lemburPada($crew, '2026-11-05');
    lemburPada($crew, '2026-11-27');

    $semua = $this->getJson('/api/v1/hris/lembur/saya', lemburCrew($crew))->assertOk()->json('data');
    expect(array_column($semua, 'tanggal'))->toBe(['2026-11-27', '2026-11-05']);

    $nov = $this->getJson('/api/v1/hris/lembur/saya?bulan=2026-11', lemburCrew($crew))->assertOk()->json('data');
    expect($nov)->toHaveCount(2);
    expect($this->getJson('/api/v1/hris/lembur/saya?bulan=2026-12', lemburCrew($crew))->assertOk()->json('data'))->toBe([]);
});

it('lists one run month for HR and refuses plain crew', function () {
    $crew = lemburSiap();
    lemburPada($crew, '2026-11-05');
    lemburPada($crew, '2026-11-30');
    lemburPada($crew, '2026-12-01');

    $this->getJson('/api/v1/hris/lembur?bulan=2026-11', lemburCrew($crew))->assertStatus(403);
    $this->app['auth']->forgetGuards();

    $h = lemburHr();
    expect(array_column($this->getJson('/api/v1/hris/lembur?bulan=2026-11', $h)->assertOk()->json('data'), 'tanggal'))
        ->toBe(['2026-11-30', '2026-11-05']);
    expect(array_column($this->getJson('/api/v1/hris/lembur?bulan=2026-12', $h)->assertOk()->json('data'), 'tanggal'))
        ->toBe(['2026-12-01']);
    $this->getJson('/api/v1/hris/lembur', $h)->assertStatus(422);
});

it('scopes the list to the divisions a Kepala Divisi heads', function () {
    $crew = lemburSiap();
    lemburPada($crew, '2026-11-05');

    $data = $this->getJson('/api/v1/hris/lembur?bulan=2026-11', lemburHead())->assertOk()->json('data');
    expect(array_column($data, 'user_id'))->toBe([$crew]);
});

/** Like lemburAjukan, but the overrides win over the defaults (tanggal, selesai, …). */
function lemburAjukanSusun(string $uid, array $over = []): HrisLembur
{
    return app(HrisLemburService::class)->create(hrisMe($uid), $over + [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true,
    ]);
}

it('stores the dispensasi flag and shows it to the approvers', function () {
    $crew = lemburSiap();
    hrisHoliday('2026-11-10', 'Libur uji');
    $biasa = lemburAjukanSusun($crew);
    $libur = lemburAjukanSusun($crew, ['tanggal' => '2026-11-10', 'dispensasi' => true]);

    expect((bool) $biasa->fresh()->dispensasi)->toBeFalse()
        ->and((bool) $libur->fresh()->dispensasi)->toBeTrue();

    $daftar = test()->getJson('/api/v1/hris/lembur?bulan=2026-11', lemburHead())->assertOk()->json('data');
    $rows = collect($daftar['data'] ?? $daftar);
    expect($rows->firstWhere('id', $libur->id)['dispensasi'])->toBeTrue()
        ->and($rows->firstWhere('id', $biasa->id)['dispensasi'])->toBeFalse();

    $r = test()->postJson("/api/v1/hris/lembur/{$libur->id}/kepala", ['status' => 'DISETUJUI'], lemburHead())
        ->assertOk()->json('data');
    expect($r['dispensasi'])->toBeTrue();
});

it('still refuses a company holiday filing without dispensasi', function () {
    $crew = lemburSiap();
    app(HrisCalendarService::class)
        ->save(['tanggal' => '2026-11-11', 'nama' => 'Libur perusahaan uji', 'jenis' => 'PERUSAHAAN'], 'test');

    $e = hrisError(fn () => lemburAjukanSusun($crew, ['tanggal' => '2026-11-11']));
    expect($e->errorCode)->toBe('validation_failed');
    expect(lemburAjukanSusun($crew, ['tanggal' => '2026-11-11', 'dispensasi' => true])->fresh()->dispensasi)->toBeTrue();
});

it('does not replay a lembur filing when the dispensasi flag differs', function () {
    $crew = lemburSiap();
    lemburAjukanSusun($crew, ['dispensasi' => true, 'idempotency_key' => 'disp-1']);

    $e = hrisError(fn () => lemburAjukanSusun($crew, ['dispensasi' => false, 'idempotency_key' => 'disp-1']));
    expect($e->errorCode)->toBe('idempotency_bentrok');
});

it('files lembur on a CUTI_BERSAMA day as a normal day without dispensasi', function () {
    $crew = lemburSiap();
    hrisHoliday('2026-11-10', 'Cuti bersama uji', 'CUTI_BERSAMA');
    hrisHoliday('2026-11-11', 'Libur uji');

    expect((bool) lemburAjukanSusun($crew, ['tanggal' => '2026-11-10'])->fresh()->dispensasi)->toBeFalse();
    $e = hrisError(fn () => lemburAjukanSusun($crew, ['tanggal' => '2026-11-11']));
    expect($e->getMessage())->toContain('Tanggal merah');
});
