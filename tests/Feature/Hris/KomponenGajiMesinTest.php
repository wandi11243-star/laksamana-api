<?php

declare(strict_types=1);

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Services\HrisPayrollHitung;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

function mesinTerUji(): array
{
    return [[
        'tahun' => 2026,
        'baris' => [
            ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0],
            ['kategori' => 'A', 'penghasilanSampai' => 10000000, 'tarifPersen' => 5],
        ],
    ]];
}

function mesinBpjsUji(): array
{
    return [[
        'tahun' => 2026,
        'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4,
        'batasUpahKesehatan' => 12000000,
        'jhtPersenKaryawan' => 2, 'jhtPersenPerusahaan' => 3.7,
        'jpPersenKaryawan' => 1, 'jpPersenPerusahaan' => 2,
        'batasUpahJp' => 10500000,
        'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3,
    ]];
}

function siapkanMesinTest(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();

    $crewId = $orang['Bela Uji'];

    return [
        'orang' => $orang,
        'hr' => $hr,
        'finance' => $finance,
        'crew' => $crewId,
        'hHr' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))],
        'hFinance' => ['Authorization' => 'Bearer '.loginAs(officeUser($finance))],
        'hCrew' => ['Authorization' => 'Bearer '.loginAs(officeUser($crewId))],
    ];
}

it('menghitung faktor komponen per dibayar_saat untuk cuti ph izin_dibayar izin_tak_dibayar dan alpa', function () {
    $hitung = app(HrisPayrollHitung::class);

    // Structure with two components:
    // 1. jabatan: dibayar_saat: ['cuti', 'ph', 'izin_dibayar']
    // 2. kerajinan: dibayar_saat: [] (only paid for actual presence)
    // 3. transport: dibayar_saat: ['ph']
    $komponenKatalog = [
        ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
        ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'aktif' => true, 'dibayar_saat' => []],
        ['kode' => 'transport', 'nama' => 'TJ Transport', 'aktif' => true, 'dibayar_saat' => ['ph']],
    ];

    $struktur = [
        'pokok' => 2500000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 500000, 'kena_pajak' => true, 'kena_bpjs' => true],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'nominal' => 250000, 'kena_pajak' => true, 'kena_bpjs' => true],
            ['kode' => 'transport', 'nama' => 'TJ Transport', 'nominal' => 250000, 'kena_pajak' => true, 'kena_bpjs' => true],
        ],
    ];

    // Attendance breakdown:
    // hari_kerja: 25
    // hadir: 20
    // cuti: 2
    // ph: 1
    // izin_dibayar: 1
    // izin_tak_dibayar: 1
    // alpa: 0
    // Total hari_dibayar = 20 + 2 + 1 + 1 = 24
    $hadir = [
        'bulan' => '2026-10',
        'hari_kerja' => 25,
        'hadir' => 20,
        'prorata_hari' => 24,
        'sumber' => 'absensi',
        'rincian' => [
            'cuti' => 2,
            'ph' => 1,
            'izin_dibayar' => 1,
            'izin_tak_dibayar' => 1,
            'alpa' => 0,
        ],
    ];

    $pengaturan = ['komponenGaji' => $komponenKatalog];
    $hasil = $hitung->hitung($struktur, $hadir, $pengaturan);

    // Pokok: dibayar penuh untuk hari_dibayar = 24 / 25
    // 2.500.000 * 24 / 25 = 2.400.000
    expect($hasil['pokok'])->toBe(2400000);

    $komp = collect($hasil['komponen'])->keyBy('kode');

    // 1. jabatan: dibayar_saat includes cuti, ph, izin_dibayar -> hari_komponen = 24
    // 500.000 * 24 / 25 = 480.000
    expect($komp->get('jabatan')['nilai'])->toBe(480000);

    // 2. kerajinan: dibayar_saat is empty -> excluded: cuti (2), ph (1), izin_dibayar (1) -> hari_komponen = 24 - 4 = 20 (hadir only)
    // 250.000 * 20 / 25 = 200.000
    expect($komp->get('kerajinan')['nilai'])->toBe(200000);

    // 3. transport: dibayar_saat is ['ph'] -> excluded: cuti (2), izin_dibayar (1) -> hari_komponen = 24 - 3 = 21 (hadir + ph)
    // 250.000 * 21 / 25 = 210.000
    expect($komp->get('transport')['nilai'])->toBe(210000);
});

it('kerajinan bernama Voucher Makan tetap dibayar penuh sesuai aturan dan masuk upah harian kompensasi cuti', function () {
    ['orang' => $orang, 'hHr' => $h] = siapkanMesinTest();

    // Set structure for Eka with TJ Kerajinan (Voucher Makan)
    $ekaUid = $orang['Eka Uji'];
    $urlStruktur = "/api/v1/hris/payroll/struktur/{$ekaUid}";

    $this->putJson($urlStruktur, [
        'pokok' => 2000000,
        'tunjangan' => [
            [
                'kode' => 'kerajinan',
                'nama' => 'TJ Kerajinan (Voucher Makan)',
                'nominal' => 500000,
                'kena_pajak' => true,
                'kena_bpjs' => false,
            ],
            [
                'kode' => 'makan',
                'nama' => 'Uang Makan',
                'nominal' => 250000,
                'kena_pajak' => false,
                'kena_bpjs' => false,
            ],
        ],
    ], $h)->assertOk();

    // Draft payroll month
    $urlRun = '/api/v1/hris/payroll/run/'.Skenario::BULAN;
    $baca = $this->getJson($urlRun, $h)->assertOk()->json('data');

    // Eka is in keluar_bulan_ini: check her compensation suggestion
    $eka = collect($baca['keluar_bulan_ini'])->firstWhere('user_id', $ekaUid);
    expect($eka)->not->toBeNull();

    // Standard working days from settings = 26.
    // Monthly wage base for leave compensation includes pokok (2.000.000) + kerajinan (500.000) = 2.500.000
    // Uang makan (250.000) is excluded because its kode is 'makan'!
    // Upah harian = 2.500.000 / 26 = 96.154 (with 3 days unused leave = 288.462)
    expect($eka['upah_harian'])->toBe(96154);
    expect($eka['usulan_kompensasi'])->toBe(288462);
});

it('koreksi manual hadir dan prorata_hari memakai faktor prorata flat untuk semua komponen', function () {
    $hitung = app(HrisPayrollHitung::class);

    $struktur = [
        'pokok' => 2500000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 500000],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'nominal' => 250000],
        ],
    ];

    // Manual prorata_hari set by HR
    $hadirManual = [
        'bulan' => '2026-10',
        'hari_kerja' => 25,
        'hadir' => 15,
        'prorata_hari' => 15,
        'hari_manual' => true,
        'prorata_hari_manual' => true,
        'sumber' => 'absensi',
        'rincian' => [
            'cuti' => 2,
            'ph' => 0,
            'izin_dibayar' => 0,
            'izin_tak_dibayar' => 0,
            'alpa' => 0,
        ],
    ];

    $pengaturan = [
        'komponenGaji' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'aktif' => true, 'dibayar_saat' => ['cuti']],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'aktif' => true, 'dibayar_saat' => []],
        ],
    ];

    $hasil = $hitung->hitung($struktur, $hadirManual, $pengaturan);

    // Both components should prorate flat at 15 / 25 = 0.6
    $komp = collect($hasil['komponen'])->keyBy('kode');
    expect($komp->get('jabatan')['nilai'])->toBe((int) (500000 * 15 / 25)); // 300.000
    expect($komp->get('kerajinan')['nilai'])->toBe((int) (250000 * 15 / 25)); // 150.000
});

it('koreksi telat_kali dan koreksi hadir tetap mengurangi kerajinan untuk hari cuti sedangkan prorata_hari dan hari_kerja memakai faktor rata', function () {
    ['orang' => $orang, 'hHr' => $h] = siapkanMesinTest();

    $ciciUid = $orang['Cici Uji'];
    // Cici has 2 leave days (cuti), 1 paid izin, worked 23 days out of 27 in calendar, standard month 26 days.
    // Total hari_dibayar = 26 (hadir 23 + cuti 2 + izin_dibayar 1).
    // Set Cici's structure with coded components:
    // 1. jabatan: dibayar_saat includes cuti -> full 26/26 = 520.000
    // 2. kerajinan: dibayar_saat is [] -> cuti (2) and izin_dibayar (1) not paid -> hari_komponen = 26 - 3 = 23 -> 260.000 * 23 / 26 = 230.000
    $this->putJson("/api/v1/hris/payroll/struktur/{$ciciUid}", [
        'pokok' => 2600000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 520000],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'nominal' => 260000],
        ],
    ], $h)->assertOk();

    $urlRun = '/api/v1/hris/payroll/run/'.Skenario::BULAN;

    // Case 1: HR corrects only telat_kali (sumber becomes 'manual', but rincian exists and hari_manual is false)
    // Kerajinan MUST still reduce for leave days!
    $this->postJson($urlRun.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            ['user_id' => $ciciUid, 'telat_kali' => 2],
        ],
    ], $h)->assertOk();

    $draf1 = $this->getJson($urlRun, $h)->assertOk()->json('data');
    $cici1 = collect($draf1['baris'])->firstWhere('user_id', $ciciUid);
    $komp1 = collect($cici1['komponen'])->keyBy('kode');
    // hari_kerja = 27 (Monday-Saturday days in Oct 2026), hari_dibayar = 26 (hadir 23 + cuti 2 + izin_dibayar 1)
    // Kerajinan: dibayar_saat is [] -> hari_tidak_dibayar = cuti (2) + izin_dibayar (1) = 3
    // hari_komponen = 26 - 3 = 23 -> round(260000 * 23 / 27) = 221481
    // Jabatan: dibayar_saat is [cuti, ph, izin_dibayar] -> hari_komponen = 26 -> round(520000 * 26 / 27) = 500741
    expect($komp1->get('kerajinan')['nilai'])->toBe(221481)
        ->and($komp1->get('jabatan')['nilai'])->toBe(500741);

    // Case 2: HR corrects hadir to 22 (without touching prorata_hari or hari_kerja)
    // Cuti (2) and izin_dibayar (1) still reduce kerajinan:
    // hari_dibayar = 22 + 2 + 1 = 25.
    // hari_komponen = 25 - 3 = 22. Kerajinan = round(260000 * 22 / 27) = 211852
    $this->postJson($urlRun.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            ['user_id' => $ciciUid, 'hadir' => 22],
        ],
    ], $h)->assertOk();

    $draf2 = $this->getJson($urlRun, $h)->assertOk()->json('data');
    $cici2 = collect($draf2['baris'])->firstWhere('user_id', $ciciUid);
    $komp2 = collect($cici2['komponen'])->keyBy('kode');
    expect($komp2->get('kerajinan')['nilai'])->toBe(211852);

    // Case 3: HR explicitly provides prorata_hari (e.g. 13)
    // Both components MUST use flat proration factor (13 / 27)
    // Kerajinan = round(260000 * 13 / 27) = 125185
    // Jabatan = round(520000 * 13 / 27) = 250370
    $this->postJson($urlRun.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            ['user_id' => $ciciUid, 'prorata_hari' => 13],
        ],
    ], $h)->assertOk();

    $draf3 = $this->getJson($urlRun, $h)->assertOk()->json('data');
    $cici3 = collect($draf3['baris'])->firstWhere('user_id', $ciciUid);
    $komp3 = collect($cici3['komponen'])->keyBy('kode');
    expect($komp3->get('kerajinan')['nilai'])->toBe(125185)
        ->and($komp3->get('jabatan')['nilai'])->toBe(250370);

    // Case 4: HR explicitly provides hari_kerja (e.g. 20)
    // hari_manual is true, so both components use flat factor
    $this->postJson($urlRun.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            ['user_id' => $ciciUid, 'hari_kerja' => 20],
        ],
    ], $h)->assertOk();

    $draf4 = $this->getJson($urlRun, $h)->assertOk()->json('data');
    $cici4 = collect($draf4['baris'])->firstWhere('user_id', $ciciUid);
    $komp4 = collect($cici4['komponen'])->keyBy('kode');
    expect($komp4->get('kerajinan')['nilai'])->toBe(260000)
        ->and($komp4->get('jabatan')['nilai'])->toBe(520000);
});

it('tarif makan per orang: dikonfigurasi, kosong fallback, dan eksplisit 0', function () {
    ['orang' => $orang, 'hHr' => $h] = siapkanMesinTest();

    $andiUid = $orang['Andi Uji'];
    $belaUid = $orang['Bela Uji'];
    $ciciUid = $orang['Cici Uji'];

    // 1. Andi gets custom tarif_harian = 30000
    $this->putJson("/api/v1/hris/payroll/struktur/{$andiUid}", [
        'tunjangan' => [
            ['kode' => 'makan', 'nama' => 'Uang Makan', 'nominal' => 0, 'tarif_harian' => 30000],
        ],
    ], $h)->assertOk();

    // 2. Bela gets explicit tarif_harian = 0
    $this->putJson("/api/v1/hris/payroll/struktur/{$belaUid}", [
        'tunjangan' => [
            ['kode' => 'makan', 'nama' => 'Uang Makan', 'nominal' => 0, 'tarif_harian' => 0],
        ],
    ], $h)->assertOk();

    // 3. Cici has empty / null tarif_harian -> falls back to table (default 25000)
    $this->putJson("/api/v1/hris/payroll/struktur/{$ciciUid}", [
        'tunjangan' => [
            ['kode' => 'makan', 'nama' => 'Uang Makan', 'nominal' => 0],
        ],
    ], $h)->assertOk();

    $urlRun = '/api/v1/hris/payroll/run/'.Skenario::BULAN;
    $this->postJson($urlRun.'/susun', ['baris' => Skenario::barisHr($orang)], $h)->assertOk();
    $draf = $this->getJson($urlRun, $h)->assertOk()->json('data');

    $baris = collect($draf['baris'])->keyBy('user_id');

    // Andi: 27 hari makan * 30000 = 810000
    expect($baris->get($andiUid)['hari_makan'])->toBe(27);
    expect($baris->get($andiUid)['uang_makan'])->toBe(810000);

    // Bela: 26 hari makan * 0 = 0 (NOT fallback to table!)
    expect($baris->get($belaUid)['hari_makan'])->toBe(26);
    expect($baris->get($belaUid)['uang_makan'])->toBe(0);

    // Cici: 23 hari makan * 25000 = 575000
    expect($baris->get($ciciUid)['hari_makan'])->toBe(23);
    expect($baris->get($ciciUid)['uang_makan'])->toBe(575000);
});

it('validasi katalog komponen gaji: regex, nama wajib, dibayar_saat, kode hilang, dan reserved pokok makan', function () {
    ['hHr' => $h] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/pengaturan';

    // 1. Invalid regex on kode
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'Invalid-Kode!', 'nama' => 'Nama', 'dibayar_saat' => []],
        ],
    ], $h)->assertStatus(422);

    // 2. Missing name
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'valid_kode', 'nama' => '', 'dibayar_saat' => []],
        ],
    ], $h)->assertStatus(422);

    // 3. Invalid dibayar_saat option
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'valid_kode', 'nama' => 'Valid', 'dibayar_saat' => ['alpa']],
        ],
    ], $h)->assertStatus(422);

    // 4. Reserved 'pokok'
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'pokok', 'nama' => 'Gaji Pokok', 'dibayar_saat' => []],
        ],
    ], $h)->assertStatus(422);

    // 5. Reserved 'makan'
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'makan', 'nama' => 'Uang Makan', 'dibayar_saat' => []],
        ],
    ], $h)->assertStatus(422);

    // 6. Existing code removed from list
    // Default catalog has: jabatan, transport, kehadiran, kesehatan, project, kerajinan
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'dibayar_saat' => []],
            // missing transport, kehadiran, etc.
        ],
    ], $h)->assertStatus(422);

    // 7. Valid update with deactivating an existing code
    $this->putJson($url, [
        'komponenGaji' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'transport', 'nama' => 'TJ Transport', 'aktif' => false, 'dibayar_saat' => ['cuti']],
            ['kode' => 'kehadiran', 'nama' => 'TJ Kehadiran', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph']],
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'project', 'nama' => 'TJ Project', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'aktif' => true, 'dibayar_saat' => []],
            ['kode' => 'insentif_khusus', 'nama' => 'Insentif Khusus', 'aktif' => true, 'dibayar_saat' => ['ph']],
        ],
    ], $h)->assertOk();
});

it('simulasi ditolak 403 untuk kru', function () {
    ['hCrew' => $hCrew] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/struktur/simulasi';

    $payload = [
        'pokok' => 3000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 500000],
        ],
        'hari_kerja' => 25,
        'hadir' => 22,
        'cuti' => 2,
        'ph' => 1,
        'izin_dibayar' => 0,
        'izin_tak_dibayar' => 0,
        'alpa' => 0,
    ];

    $this->postJson($url, $payload, $hCrew)->assertForbidden();
});

it('simulasi diizinkan untuk HR dan memvalidasi rentang hari', function () {
    ['hHr' => $hHr] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/struktur/simulasi';

    $payload = [
        'pokok' => 3000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 500000],
        ],
        'hari_kerja' => 25,
        'hadir' => 22,
        'cuti' => 2,
        'ph' => 1,
        'izin_dibayar' => 0,
        'izin_tak_dibayar' => 0,
        'alpa' => 0,
        'telat_kali' => 1,
        'tarif_harian' => 20000,
    ];

    $resHr = $this->postJson($url, $payload, $hHr)->assertOk()->json('data');
    expect($resHr)->toHaveKeys(['komponen', 'uang_makan', 'potongan', 'thp']);

    // Validation: hari_kerja out of bounds
    $this->postJson($url, [...$payload, 'hari_kerja' => 0], $hHr)->assertStatus(422);
    $this->postJson($url, [...$payload, 'hari_kerja' => 32], $hHr)->assertStatus(422);

    // Validation: total days exceed 31
    $this->postJson($url, [...$payload, 'hadir' => 25, 'cuti' => 10], $hHr)->assertStatus(422);
});

it('simulasi diizinkan untuk Finance', function () {
    ['hFinance' => $hFinance] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/struktur/simulasi';

    $payload = [
        'pokok' => 3000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 500000],
        ],
        'hari_kerja' => 25,
        'hadir' => 22,
        'cuti' => 2,
        'ph' => 1,
        'izin_dibayar' => 0,
        'izin_tak_dibayar' => 0,
        'alpa' => 0,
        'telat_kali' => 1,
        'tarif_harian' => 20000,
    ];

    $resFin = $this->postJson($url, $payload, $hFinance)->assertOk()->json('data');
    expect($resFin)->toHaveKeys(['komponen', 'uang_makan', 'potongan', 'thp']);
});

it('simulasi tidak menulis apa pun ke database dan tidak mencatat audit log', function () {
    ['hHr' => $hHr] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/struktur/simulasi';

    $payload = [
        'pokok' => 4000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 600000],
        ],
        'hari_kerja' => 25,
        'hadir' => 25,
        'cuti' => 0,
        'ph' => 0,
        'izin_dibayar' => 0,
        'izin_tak_dibayar' => 0,
        'alpa' => 0,
    ];

    $auditCountBefore = HrisAudit::query()->count();

    $res = $this->postJson($url, $payload, $hHr)->assertOk()->json('data');
    expect($res['thp'])->toBe(4600000);

    $auditCountAfter = HrisAudit::query()->count();
    expect($auditCountAfter)->toBe($auditCountBefore);
});

it('pajak dan BPJS menyala dengan baris berkode baru', function () {
    ['hHr' => $hHr, 'orang' => $orang] = siapkanMesinTest();

    // Enable pajak and BPJS in settings with required tables
    $this->putJson('/api/v1/hris/payroll/pengaturan', [
        'pajakAktif' => true,
        'bpjsAktif' => true,
        'terPerTahun' => mesinTerUji(),
        'bpjsPerTahun' => mesinBpjsUji(),
    ], $hHr)->assertOk();

    // Set salary structure with coded allowances for Andi
    $andiUid = $orang['Andi Uji'];
    $this->putJson("/api/v1/hris/payroll/struktur/{$andiUid}", [
        'pokok' => 5000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 1000000, 'kena_pajak' => true, 'kena_bpjs' => true],
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'nominal' => 500000, 'kena_pajak' => true, 'kena_bpjs' => false],
        ],
    ], $hHr)->assertOk();

    $urlRun = '/api/v1/hris/payroll/run/'.Skenario::BULAN;
    $this->postJson($urlRun.'/susun', ['baris' => Skenario::barisHr($orang)], $hHr)->assertOk();
    $draf = $this->getJson($urlRun, $hHr)->assertOk()->json('data');

    $barisAndi = collect($draf['baris'])->firstWhere('user_id', $andiUid);
    expect($barisAndi)->not->toBeNull();

    // Bruto pajak should include pokok + all taxable allowances
    expect($barisAndi['bruto_pajak'])->toBeGreaterThanOrEqual(6500000);

    // Upah bpjs includes pokok (5jt) + TJ Jabatan (1jt).
    // TJ Kesehatan (500k) is correctly excluded because kena_bpjs: false is honored.
    expect($barisAndi['upah_bpjs'])->toBe(6000000);

    // BPJS karyawan should be calculated and > 0
    expect($barisAndi['bpjs_karyawan']['total'])->toBeGreaterThan(0);

    // Coded 'makan' row with kena_bpjs: true makes uang makan count towards upah BPJS
    $this->putJson("/api/v1/hris/payroll/struktur/{$andiUid}", [
        'pokok' => 5000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 1000000, 'kena_pajak' => true, 'kena_bpjs' => true],
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'nominal' => 500000, 'kena_pajak' => true, 'kena_bpjs' => false],
            ['kode' => 'makan', 'nama' => 'Uang Makan', 'nominal' => 0, 'kena_pajak' => true, 'kena_bpjs' => true],
        ],
    ], $hHr)->assertOk();

    $this->postJson($urlRun.'/susun', ['baris' => Skenario::barisHr($orang)], $hHr)->assertOk();
    $drafMakan = $this->getJson($urlRun, $hHr)->assertOk()->json('data');

    $barisAndiMakan = collect($drafMakan['baris'])->firstWhere('user_id', $andiUid);
    expect($barisAndiMakan)->not->toBeNull();
    expect($barisAndiMakan['upah_bpjs'])->toBe(6675000);
});

it('simulasi: ptkp kustom menentukan kategori TER, status probation atau tetap, dan resolusi tarif makan via user_id', function () {
    ['hHr' => $hHr, 'orang' => $orang] = siapkanMesinTest();
    $url = '/api/v1/hris/payroll/struktur/simulasi';

    // 1. Enable tax with distinct TER rates for category A, B, C
    $this->putJson('/api/v1/hris/payroll/pengaturan', [
        'pajakAktif' => true,
        'terPerTahun' => [[
            'tahun' => 2026,
            'baris' => [
                ['kategori' => 'A', 'penghasilanSampai' => 10000000, 'tarifPersen' => 2],
                ['kategori' => 'B', 'penghasilanSampai' => 10000000, 'tarifPersen' => 4],
                ['kategori' => 'C', 'penghasilanSampai' => 10000000, 'tarifPersen' => 7],
            ],
        ]],
    ], $hHr)->assertOk();

    $basePayload = [
        'pokok' => 5000000,
        'hari_kerja' => 25,
        'hadir' => 25,
        'cuti' => 0,
        'ph' => 0,
        'izin_dibayar' => 0,
        'izin_tak_dibayar' => 0,
        'alpa' => 0,
    ];

    // Default PTKP (TK/0) -> Kategori A -> tarif 2% on 5.000.000 gross-up
    $resDefault = $this->postJson($url, $basePayload, $hHr)->assertOk()->json('data');
    expect($resDefault['potongan']['pph_ter'])->toBeGreaterThan(0);

    // Custom PTKP (K/3) -> Kategori C -> tarif 7% -> higher PPh TER
    $resK3 = $this->postJson($url, [...$basePayload, 'ptkp' => 'K/3'], $hHr)->assertOk()->json('data');
    expect($resK3['potongan']['pph_ter'])->toBeGreaterThan($resDefault['potongan']['pph_ter']);

    // 2. Status validation: 'probation' and 'tetap' allowed, other values 422
    $this->postJson($url, [...$basePayload, 'status' => 'tetap'], $hHr)->assertOk();
    $this->postJson($url, [...$basePayload, 'status' => 'probation'], $hHr)->assertOk();
    $this->postJson($url, [...$basePayload, 'status' => 'kontrak'], $hHr)->assertStatus(422);
    $this->postJson($url, [...$basePayload, 'status' => 'invalid'], $hHr)->assertStatus(422);

    // 3. user_id & tarif_harian resolution:
    // Without both: tarif_harian is null, uang_makan is 0
    $resTanpaKeduanya = $this->postJson($url, $basePayload, $hHr)->assertOk()->json('data');
    expect($resTanpaKeduanya['tarif_harian'])->toBeNull()
        ->and($resTanpaKeduanya['uang_makan'])->toBe(0);

    // When user_id is provided and tarif_harian is omitted: resolves from HrisMealService (default 25.000 for Andi)
    $andiUid = $orang['Andi Uji'];
    $resUser = $this->postJson($url, [...$basePayload, 'user_id' => $andiUid], $hHr)->assertOk()->json('data');
    expect($resUser['tarif_harian'])->toBe(25000)
        ->and($resUser['uang_makan'])->toBe(25 * 25000); // 625.000
});

it('validasi bersihTunjangan: menolak kode tidak dikenal dan tarif_harian pada non-makan, tetapi struktur lama tanpa kode bisa disimpan', function () {
    ['hHr' => $hHr, 'orang' => $orang] = siapkanMesinTest();
    $uid = $orang['Andi Uji'];
    $url = "/api/v1/hris/payroll/struktur/{$uid}";

    // 1. Unknown kode rejected with 422
    $this->putJson($url, [
        'pokok' => 3000000,
        'tunjangan' => [
            ['kode' => 'kode_tidak_ada_di_katalog', 'nama' => 'TJ Aneh', 'nominal' => 100000],
        ],
    ], $hHr)->assertStatus(422);

    // 2. tarif_harian on non-makan row rejected with 422
    $this->putJson($url, [
        'pokok' => 3000000,
        'tunjangan' => [
            ['kode' => 'jabatan', 'nama' => 'TJ Jabatan', 'nominal' => 100000, 'tarif_harian' => 20000],
        ],
    ], $hHr)->assertStatus(422);

    // 3. Old structure without kode can be saved successfully
    $this->putJson($url, [
        'pokok' => 3000000,
        'tunjangan' => [
            ['nama' => 'Tunjangan Lama 1', 'nominal' => 200000],
            ['nama' => 'Tunjangan Lama 2', 'nominal' => 300000],
        ],
    ], $hHr)->assertOk();
});
