<?php

use App\Modules\Hris\Models\HrisBpjsTarif;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPajakTer;
use App\Modules\Hris\Models\HrisPayrollPengaturan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/*
 * Payroll schema (Task 0): the eight tables exist on `core` with their
 * unique guards — one run per month, one slip per (run, user), one
 * structure per user, and idempotency keys on lembur/klaim.
 */

it('tabel payroll ada dan struktur unik', function () {
    foreach (['hris_payroll_pengaturan', 'hris_gaji_struktur', 'hris_lembur', 'hris_klaim',
        'hris_payroll_run', 'hris_payroll_slip', 'hris_pajak_ter', 'hris_bpjs_tarif'] as $tabel) {
        expect(Schema::connection('core')->hasTable($tabel))->toBeTrue($tabel);
    }

    // run kedua bulan sama → unique violation
    HrisPayrollRun::query()->create(['bulan' => '2026-09', 'status' => 'DRAF']);
    expect(fn () => HrisPayrollRun::query()->create(['bulan' => '2026-09', 'status' => 'DRAF']))
        ->toThrow(QueryException::class);
});

it('menegakkan keunikan slip, struktur, dan idempotency key', function () {
    $run = HrisPayrollRun::query()->create(['bulan' => '2026-09', 'status' => 'DRAF']);
    HrisPayrollSlip::query()->create(['run_id' => $run->id, 'user_id' => 'u-dwipa', 'isi' => ['pokok' => 100]]);
    expect(fn () => HrisPayrollSlip::query()->create(
        ['run_id' => $run->id, 'user_id' => 'u-dwipa', 'isi' => ['pokok' => 100]]))
        ->toThrow(QueryException::class);

    HrisGajiStruktur::query()->create(['user_id' => 'u-dwipa', 'pokok' => 5000000]);
    expect(fn () => HrisGajiStruktur::query()->create(['user_id' => 'u-dwipa', 'pokok' => 1]))
        ->toThrow(QueryException::class);

    HrisLembur::query()->create(['user_id' => 'u-dwipa', 'tanggal' => '2026-09-05',
        'mulai' => '18:00', 'selesai' => '20:00', 'jam' => 2, 'idempotency_key' => 'lembur-1']);
    expect(fn () => HrisLembur::query()->create(['user_id' => 'u-dwipa', 'tanggal' => '2026-09-06',
        'mulai' => '18:00', 'selesai' => '19:00', 'jam' => 1, 'idempotency_key' => 'lembur-1']))
        ->toThrow(QueryException::class);

    HrisKlaim::query()->create(['user_id' => 'u-dwipa', 'kategori' => 'PARKIR',
        'nominal' => 25000, 'tanggal' => '2026-09-05', 'idempotency_key' => 'klaim-1']);
    expect(fn () => HrisKlaim::query()->create(['user_id' => 'u-dwipa', 'kategori' => 'BENSIN',
        'nominal' => 50000, 'tanggal' => '2026-09-06', 'idempotency_key' => 'klaim-1']))
        ->toThrow(QueryException::class);
});

it('menyimpan pengaturan versi, TER tahunan, dan tarif BPJS tahunan', function () {
    $atur = HrisPayrollPengaturan::query()->create(['versi' => 1, 'isi' => ['ump' => 3000000]]);
    expect($atur->isi)->toBe(['ump' => 3000000]);

    $ter = HrisPajakTer::query()->create(['tahun' => 2026, 'baris' => [['lapis' => 'A', 'tarif' => 0]]]);
    expect($ter->baris)->toBe([['lapis' => 'A', 'tarif' => 0]]);

    $bpjs = HrisBpjsTarif::query()->create(['tahun' => 2026, 'baris' => ['jhtPekerja' => 2]]);
    expect($bpjs->baris)->toBe(['jhtPekerja' => 2]);
});
