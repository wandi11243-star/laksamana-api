<?php

declare(strict_types=1);

use App\Modules\Hris\Services\HrisPayrollHitung;
use App\Modules\Hris\Services\HrisPayrollRunService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * Tahap 0: Locking test pinning existing payroll behaviour.
 * Total October must remain Rp21.795.000, per person, on draft, slip, and bank file.
 * Old allowance lines without 'kode' must yield identical numbers and sidik_draf
 * when versi_pengaturan is the same.
 */

function siapkanSiklusKunci(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();

    return [
        'orang' => $orang,
        'hr' => $hr,
        'finance' => $finance,
        'h' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))],
    ];
}

it('kunci siklus gaji oktober total 21795000 per orang pada draf slip dan bank', function () {
    ['orang' => $orang, 'hr' => $hr, 'finance' => $finance, 'h' => $h] = siapkanSiklusKunci();

    $url = '/api/v1/hris/payroll/run/'.Skenario::BULAN;

    // Draft with HR input (including Fani's bonus & deduction, and Eka's leave compensation)
    $this->postJson($url.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            [
                'user_id' => $orang['Eka Uji'],
                'tambahan' => [['nama' => 'Kompensasi sisa cuti (3 hari)', 'nominal' => 300000, 'kompensasi_cuti_hari' => 3]],
            ],
        ],
    ], $h)->assertOk();

    $draf = $this->getJson($url, $h)->assertOk()->json('data');
    expect($draf['jumlah_baris'])->toBe(7);

    $totalHarapan = 21795000;
    expect($draf['total_thp'])->toBe($totalHarapan);

    // Verify per person on draft
    $barisDraf = collect($draf['baris'])->keyBy('user_id');
    foreach (Skenario::HARAPAN as $nama => $harapan) {
        $uid = $orang[$nama];
        $baris = $barisDraf->get($uid);
        expect($baris)->not->toBeNull();
        expect($baris)->toMatchArray($harapan + [
            'pph_ter' => 0,
            'tunjangan_pajak' => 0,
            'bpjs_karyawan' => ['kesehatan' => 0, 'jht' => 0, 'jp' => 0, 'total' => 0],
        ]);
    }

    $sidikSebelumKunci = $draf['sidik_draf'] ?? '';
    expect($sidikSebelumKunci)->not->toBeEmpty();

    // Finance approves
    hrisSetujuFinance(Skenario::BULAN, $finance);

    // Owner locks
    $this->postJson($url.'/kunci', [], $h)->assertOk()->assertJsonPath('data.status', 'TERKUNCI');

    // Locked run verification
    $beku = $this->getJson($url, $h)->assertOk()->json('data');
    expect($beku['status'])->toBe('TERKUNCI')
        ->and($beku['total_thp'])->toBe($totalHarapan)
        ->and($beku['sidik_draf'])->toBe($sidikSebelumKunci);

    $barisBeku = collect($beku['baris'])->keyBy('user_id');
    foreach (Skenario::HARAPAN as $nama => $harapan) {
        $uid = $orang[$nama];
        $baris = $barisBeku->get($uid);
        expect($baris)->not->toBeNull();
        expect($baris)->toMatchArray($harapan);

        // Verify frozen slip per person
        $slip = app(HrisPayrollRunService::class)->slipBeku(Skenario::BULAN, $uid);
        expect($slip['thp'])->toBe($harapan['thp']);
        expect($slip['pokok'])->toBe($harapan['pokok']);
        if (isset($harapan['tunjangan_jabatan'])) {
            expect($slip['tunjangan_jabatan'])->toBe($harapan['tunjangan_jabatan']);
        }
        if (isset($harapan['transport_makan'])) {
            expect($slip['transport_makan'])->toBe($harapan['transport_makan']);
        }
    }

    // Verify bank file CSV
    $bankCsv = $this->get($url.'/bank', $h)->assertOk()->getContent();
    $lines = array_values(array_filter(explode("\n", $bankCsv)));
    expect($lines)->toHaveCount(8); // Header + 7 rows
    $thpBank = array_map(fn (string $b) => (int) substr($b, (int) strrpos($b, ',') + 1), array_slice($lines, 1));
    expect(array_sum($thpBank))->toBe($totalHarapan);
});

it('kunci baris lama tanpa kode memberi angka dan sidik draf yang sama', function () {
    ['orang' => $orang, 'finance' => $finance, 'h' => $h] = siapkanSiklusKunci();

    $url = '/api/v1/hris/payroll/run/'.Skenario::BULAN;

    // Andi's structure has allowances without 'kode': Jabatan 300000, Transport 270000
    // Susun and check Andi's row and fingerprint
    $res1 = $this->postJson($url.'/susun', [
        'baris' => [
            ...Skenario::barisHr($orang),
            [
                'user_id' => $orang['Eka Uji'],
                'tambahan' => [['nama' => 'Kompensasi sisa cuti (3 hari)', 'nominal' => 300000, 'kompensasi_cuti_hari' => 3]],
            ],
        ],
    ], $h)->assertOk()->json('data');

    $sidik1 = $res1['sidik_draf'];
    $andi1 = collect($res1['baris'])->firstWhere('user_id', $orang['Andi Uji']);

    expect($andi1['pokok'])->toBe(2700000)
        ->and($andi1['tunjangan_jabatan'])->toBe(300000)
        ->and($andi1['transport_makan'])->toBe(945000)
        ->and($andi1['thp'])->toBe(3945000);

    // Read back without modifying settings
    $res2 = $this->getJson($url, $h)->assertOk()->json('data');
    expect($res2['sidik_draf'])->toBe($sidik1)
        ->and($res2['draf_berubah'])->toBeFalse();

    $andi2 = collect($res2['baris'])->firstWhere('user_id', $orang['Andi Uji']);
    expect($andi2['pokok'])->toBe(2700000)
        ->and($andi2['tunjangan_jabatan'])->toBe(300000)
        ->and($andi2['transport_makan'])->toBe(945000)
        ->and($andi2['thp'])->toBe(3945000);
});

it('dua baris lama dalam satu kelompok pada faktor pecahan dan satu kelompok berbendera campuran saat pajak menyala', function () {
    $hitung = app(HrisPayrollHitung::class);

    // 1. Fractional factor test: 333.333 and 166.667 on 25/26 days
    // Expected old formula result: round(500.000 * 25 / 26) = 480.769
    // (Per-row would have given 320.513 + 160.257 = 480.770)
    $strukturPecahan = [
        'pokok' => 2600000,
        'tunjangan' => [
            ['nama' => 'TJ Pokok Tambahan', 'nominal' => 333333],
            ['nama' => 'TJ Tanggung Jawab', 'nominal' => 166667],
        ],
    ];

    $hadirPecahan = [
        'bulan' => '2026-10',
        'tahun' => 2026,
        'hari_kerja' => 26,
        'hadir' => 25,
        'prorata_hari' => 25,
    ];

    $hasilPecahan = $hitung->hitung($strukturPecahan, $hadirPecahan, []);

    // Pokok: 2.600.000 * 25 / 26 = 2.500.000
    expect($hasilPecahan['pokok'])->toBe(2500000)
        ->and($hasilPecahan['tunjanganJabatan'])->toBe(480769);

    // Legacy rows grouped into single entry per group in komponen
    $jabatanKomponen = array_values(array_filter($hasilPecahan['komponen'], fn ($k) => $k['kode'] === 'jabatan'));
    expect($jabatanKomponen)->toHaveCount(1)
        ->and($jabatanKomponen[0]['nama'])->toBe('Tunjangan Jabatan')
        ->and($jabatanKomponen[0]['nilai'])->toBe(480769)
        ->and($jabatanKomponen[0]['nilai'])->toBe($hasilPecahan['tunjanganJabatan']);

    // 2. Mixed tax flag in legacy group when tax is on
    // Group taints whole bucket: Row 1 is taxable (true), Row 2 is not (false) -> whole 480.769 is taxable
    $strukturPajak = [
        'pokok' => 2600000,
        'tunjangan' => [
            ['nama' => 'TJ Pokok Tambahan', 'nominal' => 333333, 'kena_pajak' => true, 'kena_bpjs' => false],
            ['nama' => 'TJ Tanggung Jawab', 'nominal' => 166667, 'kena_pajak' => false, 'kena_bpjs' => false],
        ],
        'ptkp' => 'TK/0',
    ];

    $pengaturanPajak = [
        'pajakAktif' => true,
        'terPerTahun' => [[
            'tahun' => 2026,
            'baris' => [
                ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0],
                ['kategori' => 'A', 'penghasilanSampai' => 10000000, 'tarifPersen' => 5],
            ],
        ]],
    ];

    $hasilPajak = $hitung->hitung($strukturPajak, $hadirPecahan, $pengaturanPajak);

    // Bruto pajak must include pokok (2.500.000) + entire legacy jabatan group (480.769) = 2.980.769
    expect($hasilPajak['brutoPajak'])->toBe(2980769);
});
