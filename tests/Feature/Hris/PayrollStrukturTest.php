<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Services\HrisPayrollStrukturService;

require_once __DIR__.'/helpers.php';

/*
 * Payroll struktur + pengaturan (Task 2): HR owns the salary structure per
 * user (pokok + detailed allowances with tax/BPJS flags, bank, NPWP, PTKP,
 * probation) and the versioned payroll settings. Crew are refused
 * everywhere except their own read-only structure. One Sanctum identity
 * per test (the guard caches its user).
 */

function payrollStrukturHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

it('HR simpan dan baca struktur rinci', function () {
    $h = payrollStrukturHr();

    test()->putJson('/api/v1/hris/payroll/struktur/u-dwipa', [
        'pokok' => 3000000,
        'tunjangan' => [
            ['nama' => 'Jabatan', 'nominal' => 500000, 'kena_pajak' => true, 'kena_bpjs' => true],
            ['nama' => 'Transport', 'nominal' => 300000, 'kena_pajak' => true, 'kena_bpjs' => false],
        ],
        'bank_nama' => 'BCA', 'bank_no' => '1234567890',
        'npwp' => '09.123.456.7-213.000', 'ptkp' => 'TK/0', 'probation' => false,
    ], $h)->assertOk()->assertJsonPath('data.user_id', 'u-dwipa');

    $row = test()->getJson('/api/v1/hris/payroll/struktur?user_id=u-dwipa', $h)
        ->assertOk()->json('data');
    expect($row)->toMatchArray(['user_id' => 'u-dwipa', 'pokok' => 3000000, 'ptkp' => 'TK/0']);
    expect($row['tunjangan'])->toHaveCount(2);

    // Audit carries field names only — nominals never enter the audit log.
    $audit = HrisAudit::query()->where('aksi', 'struktur_gaji_disimpan')->where('ref_id', 'u-dwipa')
        ->orderByDesc('id')->firstOrFail();
    expect(array_keys($audit->data))->toBe(['user_id', 'berubah'])
        ->and(json_encode($audit->data))->not->toMatch('/3000000|500000|1234567890/');
});

it('kru ditolak menyentuh struktur orang lain', function () {
    $kru = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];

    test()->getJson('/api/v1/hris/payroll/struktur?user_id=u-andry', $kru)->assertStatus(403);
    test()->putJson('/api/v1/hris/payroll/struktur/u-andry', ['pokok' => 3000000], $kru)->assertStatus(403);
});

it('kru boleh baca strukturnya sendiri', function () {
    app(HrisPayrollStrukturService::class)->simpanStruktur('u-dwipa', ['pokok' => 3000000], 'test');
    $kru = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];

    $saya = test()->getJson('/api/v1/hris/payroll/struktur/saya', $kru)
        ->assertOk()->json('data');
    expect($saya)->toMatchArray(['user_id' => 'u-dwipa', 'pokok' => 3000000]);
});

it('HR kelola pengaturan berversi, rentang dijaga', function () {
    $h = payrollStrukturHr();

    $awal = test()->getJson('/api/v1/hris/payroll/pengaturan', $h)->assertOk()->json('data');
    expect($awal)->toMatchArray(['maksLemburJamHari' => 4, 'tarifLemburJam' => 10000]);

    test()->putJson('/api/v1/hris/payroll/pengaturan',
        ['maksLemburJamHari' => 3, 'tarifLemburJam' => 15000], $h)
        ->assertOk()->assertJsonPath('data.maksLemburJamHari', 3);

    $lagi = test()->getJson('/api/v1/hris/payroll/pengaturan', $h)->assertOk()->json('data');
    expect($lagi)->toMatchArray(['maksLemburJamHari' => 3, 'tarifLemburJam' => 15000]);

    // Out-of-range values are rejected by the service.
    test()->putJson('/api/v1/hris/payroll/pengaturan', ['pembagiJam' => 0], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    test()->putJson('/api/v1/hris/payroll/pengaturan', ['tarifLemburJam' => -1], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('kru ditolak membuka pengaturan', function () {
    $kru = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];

    test()->getJson('/api/v1/hris/payroll/pengaturan', $kru)->assertStatus(403);
    test()->putJson('/api/v1/hris/payroll/pengaturan', ['tarifLemburJam' => 20], $kru)->assertStatus(403);
});
