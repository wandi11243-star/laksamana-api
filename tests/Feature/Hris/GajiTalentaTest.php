<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisGajiTalentaService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisSlipService;
use Illuminate\Http\UploadedFile;

require_once __DIR__.'/helpers.php';

/*
 * Talenta salary report import: past months become a locked run whose rows
 * belong to no HRIS user, so the month report can total them.
 */

/** [id, nama, jabatan, organisasi, pokok, makan, bonus, denda, kasbon, thp?] */
function gajiTalentaBerkas(array $orang, ?int $grandTotal = null, string $judul = 'Salary Report 1 2026'): string
{
    $rows = [1 => ['PT Contoh'], 2 => [$judul],
        3 => ['Employee ID', 'Full Name', 'Job Position', 'Organization', 'Basic Salary', 'Allowance', '', 'Total Allowance',
            'Deduction', '', 'Total Deduction', 'PPH 21 Payment', 'Take Home Pay'],
        4 => ['', '', '', '', '', 'Tunjangan Makan', 'Bonus', '', 'Denda Keterlambatan', 'Kasbon', '', '', '']];
    $jml = array_fill(4, 9, 0);
    foreach ($orang as $o) {
        [$id, $nama, $jab, $org, $pokok, $makan, $bonus, $denda, $kasbon] = $o;
        $r = [$id, $nama, $jab, $org, $pokok, $makan, $bonus, $makan + $bonus, $denda, $kasbon, $denda + $kasbon, 0,
            $o[9] ?? $pokok + $makan + $bonus - $denda - $kasbon];
        foreach ($jml as $i => $v) {
            $jml[$i] = $v + $r[$i];
        }
        $rows[] = $r;
    }
    if ($grandTotal !== null) {
        $jml[12] = $grandTotal;
    }
    $rows[] = ['GRAND TOTAL', '', '', ''] + $jml;
    $xml = '';
    foreach ($rows as $n => $r) {
        $xml .= '<row r="'.$n.'">';
        foreach ($r as $i => $v) {
            $ref = chr(65 + $i).$n;
            $xml .= is_int($v) ? "<c r=\"{$ref}\"><v>{$v}</v></c>" : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>{$v}</t></is></c>";
        }
        $xml .= '</row>';
    }
    $path = tempnam(sys_get_temp_dir(), 'gaji-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/worksheets/sheet1.xml',
        '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
    $zip->close();

    return $path;
}

function gajiTalentaDuaOrang(): array
{
    return [['101', 'Rina Uji', 'Waiter', 'FOH', 1000000, 500000, 0, 20000, 0],
        ['Super Admin', 'Budi Uji', 'Finance', 'Office', 3000000, 600000, 100000, 0, 500000]];
}

it('stores the month as a locked run that the report totals per division', function () {
    hrisMakeHr('u-admin');
    $me = hrisMe('u-admin');
    $svc = app(HrisGajiTalentaService::class);

    $hasil = $svc->simpan($me, gajiTalentaBerkas(gajiTalentaDuaOrang()), '2025-12');
    expect($hasil)->toMatchArray(['bulan' => '2025-12', 'periode_berkas' => '2026-01', 'tersimpan' => 'impor',
        'jumlah_orang' => 2, 'total' => 4680000]);

    $laporan = app(HrisSlipService::class)->laporan($me, '2025-12', null);
    expect($laporan['total'])->toBe(4680000)
        ->and(array_column($laporan['baris'], 'divisi', 'nama'))->toBe(['Rina Uji' => 'Floor', 'Budi Uji' => 'Office'])
        ->and(app(HrisSlipService::class)->laporan($me, '2025-12', 'Floor')['total'])->toBe(1480000);

    $run = app(HrisPayrollRunService::class)->baca($me, '2025-12');
    expect($run['status'])->toBe('TERKUNCI')->and($run['total_thp'])->toBe(4680000)
        ->and($run['baris'][0]['komponen'][0]['nama'])->toBe('Tunjangan Makan');
    expect(json_encode(HrisAudit::query()->where('aksi', 'gaji_talenta_diimpor')->get()))->not->toContain('4680000');
});

it('replaces an earlier import of the same month instead of adding to it', function () {
    hrisMakeHr('u-admin');
    $svc = app(HrisGajiTalentaService::class);
    $svc->simpan(hrisMe('u-admin'), gajiTalentaBerkas(gajiTalentaDuaOrang()), '2025-12');
    $svc->simpan(hrisMe('u-admin'), gajiTalentaBerkas([gajiTalentaDuaOrang()[0]]), '2025-12');

    $run = HrisPayrollRun::query()->where('bulan', '2025-12')->sole();
    expect(HrisPayrollSlip::query()->where('run_id', $run->id)->pluck('user_id')->all())->toBe(['talenta-101']);
});

it('never touches a month drafted in HRIS, nor a month HRIS computes', function () {
    hrisMakeHr('u-admin');
    $svc = app(HrisGajiTalentaService::class);
    $berkas = gajiTalentaBerkas(gajiTalentaDuaOrang());
    HrisPayrollRun::query()->create(['bulan' => '2026-10', 'status' => 'DRAF', 'masukan' => ['baris' => []]]);

    expect(hrisError(fn () => $svc->simpan(hrisMe('u-admin'), $berkas, '2026-10'))->errorCode)->toBe('run_sudah_ada')
        ->and(HrisPayrollRun::query()->where('bulan', '2026-10')->value('status'))->toBe('DRAF')
        ->and(hrisError(fn () => $svc->simpan(hrisMe('u-admin'), $berkas, '2027-01'))->errorCode)->toBe('bulan_tidak_bisa_diimpor');
});

it('refuses a file whose figures do not add up, and writes nothing', function (string $berkas, string $pesan) {
    hrisMakeHr('u-admin');
    $e = hrisError(fn () => app(HrisGajiTalentaService::class)->simpan(hrisMe('u-admin'), $berkas, '2025-12'));
    expect($e->errorCode)->toBe('berkas_tidak_valid')->and($e->getMessage())->toContain($pesan)
        ->and(HrisPayrollRun::query()->where('bulan', '2025-12')->exists())->toBeFalse();
})->with([
    'one person' => fn () => [gajiTalentaBerkas([['101', 'Rina Uji', 'Waiter', 'FOH', 1000000, 500000, 0, 0, 0, 9000000]]), 'Rina Uji'],
    'grand total' => fn () => [gajiTalentaBerkas(gajiTalentaDuaOrang(), 1), 'GRAND TOTAL'],
    'same id twice' => fn () => [gajiTalentaBerkas([gajiTalentaDuaOrang()[0], gajiTalentaDuaOrang()[0]]), 'ganda'],
    'another report' => fn () => [gajiTalentaBerkas(gajiTalentaDuaOrang(), null, 'Attendance Report'), 'Salary Report'],
]);

it('previews over HTTP without saving, and only for HR', function () {
    $kirim = fn (array $h) => test()->post('/api/v1/hris/payroll/impor-talenta', [
        'berkas' => new UploadedFile(gajiTalentaBerkas(gajiTalentaDuaOrang()), 'gaji.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
    ], $h + ['Accept' => 'application/json']);
    hrisMakeHr('u-admin');
    $kirim(['Authorization' => 'Bearer '.hrisToken('u-admin')])->assertOk()
        ->assertJsonPath('data.bulan', '2026-01')->assertJsonPath('data.tersimpan', null)->assertJsonPath('data.total', 4680000);
    expect(HrisPayrollRun::query()->where('bulan', '2026-01')->exists())->toBeFalse();
});

it('accepts Rp0 for someone whose deductions exceed their pay', function () {
    hrisMakeHr('u-admin');
    $berkas = gajiTalentaBerkas([gajiTalentaDuaOrang()[0], ['102', 'Tono Uji', 'Waiter', 'FOH', 40000, 20000, 0, 110000, 0, 0]]);
    expect(app(HrisGajiTalentaService::class)->simpan(hrisMe('u-admin'), $berkas, '2026-07')['total'])->toBe(1480000);
});

it('refuses someone who is not HR', function () {
    $e = hrisError(fn () => app(HrisGajiTalentaService::class)->pratinjau(hrisMe('u-arif'), gajiTalentaBerkas(gajiTalentaDuaOrang()), null));
    expect($e->errorCode)->toBe('forbidden');
});

it('lists the twelve months of a year with totals from locked months only', function () {
    hrisMakeHr('u-admin');
    $me = hrisMe('u-admin');
    app(HrisGajiTalentaService::class)->simpan($me, gajiTalentaBerkas(gajiTalentaDuaOrang()), '2025-12');
    HrisPayrollRun::query()->create(['bulan' => '2025-11', 'status' => 'DRAF']);

    $hasil = app(HrisPayrollRunService::class)->tahun($me, 2025);
    expect($hasil['bulan'])->toHaveCount(12)->and($hasil['total_thp'])->toBe(4680000)
        ->and($hasil['bulan'][11])->toMatchArray(['bulan' => '2025-12', 'status' => 'TERKUNCI', 'jumlah_orang' => 2,
            'total_thp' => 4680000, 'dari_talenta' => true])
        ->and($hasil['bulan'][10])->toMatchArray(['status' => 'DRAF', 'total_thp' => null, 'dari_talenta' => false])
        ->and($hasil['bulan'][0]['status'])->toBe('BELUM')
        ->and(app(HrisPayrollRunService::class)->tahun($me, 2024)['total_thp'])->toBe(0);
});

it('refuses the year summary to someone outside HR and Finance', function () {
    expect(fn () => app(HrisPayrollRunService::class)->tahun(hrisMe('u-arif'), 2025))->toThrow(HrisError::class);
});
