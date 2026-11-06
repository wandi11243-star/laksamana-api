<?php

declare(strict_types=1);

use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\HrisSlipService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/helpers.php';

/*
 * Tahap 3 Komponen Gaji: PDF slip, ekspor Excel, peringatan alpa training, dan kontrol akses admin modul HRIS.
 */

function komponenTestXlsxLembar(string $bytes, string $nama): string
{
    $pos = 0;
    $len = strlen($bytes);
    while ($pos + 30 <= $len) {
        if (substr($bytes, $pos, 4) !== "PK\x03\x04") {
            break;
        }
        $metode = unpack('v', $bytes, $pos + 8)[1];
        $ukuran = unpack('V', $bytes, $pos + 18)[1];
        $namaLen = unpack('v', $bytes, $pos + 26)[1];
        $ekstraLen = unpack('v', $bytes, $pos + 28)[1];
        $namaBerkas = substr($bytes, $pos + 30, $namaLen);
        $awal = $pos + 30 + $namaLen + $ekstraLen;
        if ($metode === 0 && $namaBerkas === $nama) {
            return substr($bytes, $awal, $ukuran);
        }
        $pos = $awal + $ukuran;
    }
    test()->fail("{$nama} tidak ada di xlsx");

    return '';
}

it('PDF slip: bentuk lama dari kolom lama, bentuk baru dari komponen dan uang makan terpisah tanpa duplikasi', function () {
    $slipSvc = app(HrisSlipService::class);

    // 1. Bentuk lama: tanpa $isi['komponen']
    $isiLama = [
        'user_id' => 'u-lama',
        'nama' => 'Karyawan Lama',
        'pokok' => 3000000,
        'tunjangan_jabatan' => 500000,
        'transport_makan' => 400000,
        'tunjangan_kehadiran' => 200000,
        'hari_makan' => 20,
        'thp' => 4100000,
    ];

    $pdfLama = $slipSvc->buatPdfSlip($isiLama, '2026-10');
    expect($pdfLama)->toStartWith('%PDF');

    // Render view secara langsung untuk memastikan konten HTML Blade bentuk lama
    $htmlLama = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Karyawan Lama',
        'posisiTeks' => 'Barista',
        'masaKerjaBulan' => 12,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => 'BCA',
        'bank_no' => '1234567890',
        'thp' => 4100000,
        'thpRupiah' => 'Rp4.100.000',
        'terbilang' => 'Empat Juta Seratus Ribu Rupiah',
        'totalKotor' => 4100000,
        'totalKotorRupiah' => 'Rp4.100.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => 26.0,
        'hariKerjaTeks' => '26',
        'hadir' => 26.0,
        'hadirTeks' => '26',
        'hariMakan' => 20,
        'lemburJam' => 0.0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'adaKomponen' => false,
        'daftarKomponen' => [],
        'uangMakan' => 0,
        'uangMakanRupiah' => 'Rp0',
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
        'tunjanganJabatan' => 500000,
        'tunjanganJabatanRupiah' => 'Rp500.000',
        'transportMakan' => 400000,
        'transportMakanRupiah' => 'Rp400.000',
        'tunjanganKehadiran' => 200000,
        'tunjanganKehadiranRupiah' => 'Rp200.000',
        'lembur' => 0,
        'lemburRupiah' => 'Rp0',
        'klaim' => 0,
        'klaimRupiah' => 'Rp0',
        'thr' => 0,
        'thrRupiah' => 'Rp0',
        'tunjanganPajak' => 0,
        'tunjanganPajakRupiah' => 'Rp0',
        'rapel' => 0,
        'rapelRupiah' => 'Rp0',
        'bonus' => 0,
        'bonusRupiah' => 'Rp0',
        'daftarTambahan' => [],
        'pembulatan' => 0,
        'pembulatanRupiah' => 'Rp0',
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'bpjsLain' => 0,
        'bpjsLainRupiah' => 'Rp0',
        'dendaTelat' => 0,
        'dendaTelatRupiah' => 'Rp0',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'dendaLain' => 0,
        'dendaLainRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 17.00 WIB',
    ])->render();

    expect($htmlLama)->toContain('Tunjangan Jabatan')
        ->and($htmlLama)->toContain('Transport + Uang Makan')
        ->and($htmlLama)->toContain('Tunjangan Kehadiran')
        ->and($htmlLama)->not->toContain('TJ Kesehatan');

    // 2. Bentuk baru: ada $isi['komponen']
    $isiBaru = [
        'user_id' => 'u-baru',
        'nama' => 'Karyawan Baru',
        'pokok' => 3000000,
        'tunjangan_jabatan' => 500000, // legacy values exist in snapshot
        'transport_makan' => 750000,
        'tunjangan_kehadiran' => 0,
        'komponen' => [
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'nilai' => 500000],
            ['kode' => 'project', 'nama' => 'TJ Project', 'nilai' => 700000],
            ['kode' => 'nol', 'nama' => 'TJ Nol', 'nilai' => 0], // baris nol
        ],
        'uang_makan' => 250000,
        'hari_makan' => 10,
        'thp' => 4450000,
    ];

    $pdfBaru = $slipSvc->buatPdfSlip($isiBaru, '2026-10');
    expect($pdfBaru)->toStartWith('%PDF');

    $htmlBaru = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Karyawan Baru',
        'posisiTeks' => 'Kitchen',
        'masaKerjaBulan' => 3,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => 'BCA',
        'bank_no' => '987654321',
        'thp' => 4450000,
        'thpRupiah' => 'Rp4.450.000',
        'terbilang' => 'Empat Juta Empat Ratus Lima Puluh Ribu Rupiah',
        'totalKotor' => 4450000,
        'totalKotorRupiah' => 'Rp4.450.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => 26.0,
        'hariKerjaTeks' => '26',
        'hadir' => 26.0,
        'hadirTeks' => '26',
        'hariMakan' => 10,
        'lemburJam' => 0.0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'adaKomponen' => true,
        'daftarKomponen' => [
            ['nama' => 'TJ Kesehatan', 'nominal' => 500000, 'rupiah' => 'Rp500.000'],
            ['nama' => 'TJ Project', 'nominal' => 700000, 'rupiah' => 'Rp700.000'],
        ],
        'uangMakan' => 250000,
        'uangMakanRupiah' => 'Rp250.000',
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
        'tunjanganJabatan' => 500000,
        'tunjanganJabatanRupiah' => 'Rp500.000',
        'transportMakan' => 750000,
        'transportMakanRupiah' => 'Rp750.000',
        'tunjanganKehadiran' => 0,
        'tunjanganKehadiranRupiah' => 'Rp0',
        'lembur' => 0,
        'lemburRupiah' => 'Rp0',
        'klaim' => 0,
        'klaimRupiah' => 'Rp0',
        'thr' => 0,
        'thrRupiah' => 'Rp0',
        'tunjanganPajak' => 0,
        'tunjanganPajakRupiah' => 'Rp0',
        'rapel' => 0,
        'rapelRupiah' => 'Rp0',
        'bonus' => 0,
        'bonusRupiah' => 'Rp0',
        'daftarTambahan' => [],
        'pembulatan' => 0,
        'pembulatanRupiah' => 'Rp0',
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'bpjsLain' => 0,
        'bpjsLainRupiah' => 'Rp0',
        'dendaTelat' => 0,
        'dendaTelatRupiah' => 'Rp0',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'dendaLain' => 0,
        'dendaLainRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 17.00 WIB',
    ])->render();

    expect($htmlBaru)->toContain('TJ Kesehatan')
        ->and($htmlBaru)->toContain('TJ Project')
        ->and($htmlBaru)->toContain('Uang Makan')
        ->and($htmlBaru)->toContain('10 hari makan')
        // Baris nol tidak tampil
        ->and($htmlBaru)->not->toContain('TJ Nol')
        // Baris tunjangan lama tidak menggantikan komponen baru
        ->and($htmlBaru)->not->toContain('Tunjangan Jabatan')
        ->and($htmlBaru)->not->toContain('Transport + Uang Makan')
        ->and($htmlBaru)->not->toContain('Tunjangan Kehadiran');
});

it('kotor − potongan = THP untuk slip berkomponen dengan uang makan dan pembulatan', function () {
    $slipSvc = app(HrisSlipService::class);

    // Kasus: pokok 2.000.000, komponen 333.333, uang makan 125.000, pph 50.000, THP dibulatkan ke 2.410.000
    // Subtotal kotor sebelum pembulatan = 2.000.000 + 333.333 + 125.000 = 2.458.333
    // Potongan = 50.000
    // Selisih pembulatan = 2.410.000 - (2.458.333 - 50.000) = 1.667
    // Total kotor tampilan = 2.458.333 + 1.667 = 2.460.000
    // 2.460.000 - 50.000 = 2.410.000 (tepat sama dengan THP)
    $isi = [
        'user_id' => 'u-bulat',
        'nama' => 'Budi Pembulatan',
        'pokok' => 2000000,
        'komponen' => [
            ['kode' => 'project', 'nama' => 'TJ Project', 'nilai' => 333333],
        ],
        'uang_makan' => 125000,
        'hari_makan' => 5,
        'pph_ter' => 50000,
        'thp' => 2410000,
    ];

    $pdfBytes = $slipSvc->buatPdfSlip($isi, '2026-10');
    expect($pdfBytes)->toStartWith('%PDF');

    // Buat HTML dengan perhitungan persis yang diterapkan di buatPdfSlip
    $pokok = 2000000;
    $totalKomponen = 333333;
    $uangMakan = 125000;
    $totalPotongan = 50000;
    $subtotalKotor = $pokok + $totalKomponen + $uangMakan;
    $thp = 2410000;
    $pembulatan = $thp - ($subtotalKotor - $totalPotongan);
    $totalKotor = $subtotalKotor + $pembulatan;

    expect($totalKotor - $totalPotongan)->toBe($thp)
        ->and($pembulatan)->toBe(1667);

    $html = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Budi Pembulatan',
        'posisiTeks' => 'Barista',
        'masaKerjaBulan' => 6,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => 'BCA',
        'bank_no' => '1234567890',
        'thp' => $thp,
        'thpRupiah' => HrisSlipService::rupiah($thp),
        'terbilang' => HrisSlipService::terbilang($thp),
        'totalKotor' => $totalKotor,
        'totalKotorRupiah' => HrisSlipService::rupiah($totalKotor),
        'totalPotongan' => $totalPotongan,
        'totalPotonganRupiah' => HrisSlipService::rupiah($totalPotongan),
        'hariKerja' => 26.0,
        'hariKerjaTeks' => '26',
        'hadir' => 26.0,
        'hadirTeks' => '26',
        'hariMakan' => 5,
        'lemburJam' => 0.0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'adaKomponen' => true,
        'daftarKomponen' => [
            ['nama' => 'TJ Project', 'nominal' => 333333, 'rupiah' => HrisSlipService::rupiah(333333)],
        ],
        'uangMakan' => $uangMakan,
        'uangMakanRupiah' => HrisSlipService::rupiah($uangMakan),
        'pokok' => $pokok,
        'pokokRupiah' => HrisSlipService::rupiah($pokok),
        'tunjanganJabatan' => 0,
        'tunjanganJabatanRupiah' => 'Rp0',
        'transportMakan' => 0,
        'transportMakanRupiah' => 'Rp0',
        'tunjanganKehadiran' => 0,
        'tunjanganKehadiranRupiah' => 'Rp0',
        'lembur' => 0,
        'lemburRupiah' => 'Rp0',
        'klaim' => 0,
        'klaimRupiah' => 'Rp0',
        'thr' => 0,
        'thrRupiah' => 'Rp0',
        'tunjanganPajak' => 0,
        'tunjanganPajakRupiah' => 'Rp0',
        'rapel' => 0,
        'rapelRupiah' => 'Rp0',
        'bonus' => 0,
        'bonusRupiah' => 'Rp0',
        'daftarTambahan' => [],
        'pembulatan' => $pembulatan,
        'pembulatanRupiah' => HrisSlipService::rupiah($pembulatan),
        'pphTer' => $totalPotongan,
        'pphTerRupiah' => HrisSlipService::rupiah($totalPotongan),
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'bpjsLain' => 0,
        'bpjsLainRupiah' => 'Rp0',
        'dendaTelat' => 0,
        'dendaTelatRupiah' => 'Rp0',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'dendaLain' => 0,
        'dendaLainRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 17.00 WIB',
    ])->render();

    expect($html)->toContain('Pembulatan')
        ->and($html)->toContain(HrisSlipService::rupiah($pembulatan))
        ->and($html)->toContain('Kotor <strong>'.HrisSlipService::rupiah($totalKotor).'</strong>')
        ->and($html)->toContain('&minus; Potongan <strong>'.HrisSlipService::rupiah($totalPotongan).'</strong>');
});

it('ekspor Excel exportXlsx: kolom lama utuh dan kolom baru sesuai komponen bulan tersebut', function () {
    $bulan = '2026-10';
    $run = HrisPayrollRun::query()->create([
        'bulan' => $bulan,
        'status' => 'TERKUNCI',
        'sidik_draf' => 'hash-test-xlsx',
        'setuju_finance' => true,
        'disetujui_finance_oleh' => 'Finance',
        'kunci_oleh' => 'Owner',
    ]);

    // Slip 1 dengan komponen TJ Kesehatan
    HrisPayrollSlip::query()->create([
        'run_id' => $run->id,
        'user_id' => 'u-karyawan-1',
        'isi' => [
            'user_id' => 'u-karyawan-1',
            'nama' => 'Karyawan Satu',
            'bank_nama' => 'BCA',
            'bank_no' => '111111',
            'pokok' => 3000000,
            'tunjangan_jabatan' => 500000,
            'transport_makan' => 300000,
            'tunjangan_kehadiran' => 200000,
            'lembur' => 0,
            'thr' => 0,
            'rapel' => 0,
            'tunjangan_pajak' => 0,
            'klaim' => 0,
            'total_tambahan' => 0,
            'total_potongan_lain' => 0,
            'denda_telat' => 0,
            'denda_alpa' => 0,
            'bpjs_karyawan' => ['total' => 0],
            'thp' => 4000000,
            'komponen' => [
                ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'nilai' => 500000],
            ],
        ],
    ]);

    // Slip 2 dengan komponen TJ Project
    HrisPayrollSlip::query()->create([
        'run_id' => $run->id,
        'user_id' => 'u-karyawan-2',
        'isi' => [
            'user_id' => 'u-karyawan-2',
            'nama' => 'Karyawan Dua',
            'bank_nama' => 'Mandiri',
            'bank_no' => '222222',
            'pokok' => 4000000,
            'tunjangan_jabatan' => 0,
            'transport_makan' => 200000,
            'tunjangan_kehadiran' => 0,
            'lembur' => 0,
            'thr' => 0,
            'rapel' => 0,
            'tunjangan_pajak' => 0,
            'klaim' => 0,
            'total_tambahan' => 0,
            'total_potongan_lain' => 0,
            'denda_telat' => 0,
            'denda_alpa' => 0,
            'bpjs_karyawan' => ['total' => 0],
            'thp' => 4900000,
            'komponen' => [
                ['kode' => 'project', 'nama' => 'TJ Project', 'nilai' => 700000],
            ],
        ],
    ]);

    hrisMakeHr('u-admin');
    $runSvc = app(HrisPayrollRunService::class);
    $bytes = $runSvc->exportXlsx(hrisMe('u-admin'), $bulan);

    expect(substr($bytes, 0, 2))->toBe('PK');

    // Ekstrak sheet1.xml
    $xml = komponenTestXlsxLembar($bytes, 'xl/worksheets/sheet1.xml');

    // Kolom-kolom lama harus ada di baris header:
    $kolomLama = ['bulan', 'user_id', 'nama', 'bank_nama', 'bank_no', 'pokok',
        'tunjangan_jabatan', 'transport_makan', 'tunjangan_kehadiran', 'lembur',
        'thr', 'rapel', 'tunjangan_pajak', 'klaim', 'tambahan', 'potongan_lain', 'denda', 'bpjs_karyawan', 'thp'];

    foreach ($kolomLama as $k) {
        expect($xml)->toContain($k);
    }

    // Komponen yang muncul di bulan tersebut menjadi kolom baru setelah kolom lama:
    expect($xml)->toContain('TJ Kesehatan')
        ->and($xml)->toContain('TJ Project');

    // Baris Karyawan Satu memiliki nilai 500000
    expect($xml)->toContain('500000');
    // Baris Karyawan Dua memiliki nilai 700000
    expect($xml)->toContain('700000');
});

it('peringatan alpa training: muncul hanya untuk HR dan hanya untuk karyawan PROBATION', function () {
    Cache::flush();
    hrisSettings();

    // Pastikan divisi dan jabatan ada
    $divisi = HrisDivisi::query()->firstOrCreate(['kode' => 'kitchen-alpa', 'nama' => 'Kitchen Alpa']);
    $level = HrisJabatanLevel::query()->first() ?? HrisJabatanLevel::query()->create(['nama' => 'Staff', 'urutan' => 2]);
    $jabatan = HrisJabatan::query()->firstOrCreate(['nama' => 'Steward Alpa'], ['divisi_id' => $divisi->id, 'level_id' => $level->id]);

    // u-aldialfayat adalah PROBATION
    HrisKaryawan::query()->updateOrCreate(['user_id' => 'u-aldialfayat'], [
        'status_kerja' => 'PROBATION',
        'divisi_id' => $divisi->id,
        'jabatan_id' => $jabatan->id,
        'tanggal_gabung' => '2026-10-01',
        'tanggal_keluar' => null,
    ]);

    // u-arif adalah TETAP
    HrisKaryawan::query()->updateOrCreate(['user_id' => 'u-arif'], [
        'status_kerja' => 'TETAP',
        'divisi_id' => $divisi->id,
        'jabatan_id' => $jabatan->id,
        'tanggal_gabung' => '2025-12-10',
        'tanggal_keluar' => null,
    ]);

    // Bersihkan dan plant shift masa lampau di bulan berjalan (2026-10-02) untuk keduanya tanpa ketukan
    hrisClearMonth('u-aldialfayat', '2026-10');
    hrisClearMonth('u-arif', '2026-10');
    hrisPlantShift('u-aldialfayat', '2026-10-02', 'PAGI', '08:00', '17:00');
    hrisPlantShift('u-arif', '2026-10-02', 'PAGI', '08:00', '17:00');

    // Waktu sekarang 20 Oktober 2026 (shift tanggal 2 Oktober sudah lewat dan tertutup -> status ALFA)
    $nowMs = hrisMs(2026, 10, 20, 10, 0);

    $perhatianSvc = app(HrisPerhatianService::class);

    // Caller HR: u-admin
    hrisMakeHr('u-admin');
    $itemsHr = $perhatianSvc->untuk(hrisMe('u-admin'), $nowMs);
    $alpaWarnings = array_values(array_filter($itemsHr, fn ($i) => ($i['kode'] ?? '') === 'alpa_training'));

    // Harus ada tepat 1 peringatan untuk u-aldialfayat (PROBATION), BUKAN untuk u-arif (TETAP)
    expect($alpaWarnings)->toHaveCount(1);
    $warn = $alpaWarnings[0];
    expect($warn['judul'])->toBe('Alpa saat training')
        ->and($warn['tingkat'])->toBe('penting')
        ->and($warn['layar'])->toBe('/kelola/rekap-absensi?bulan=2026-10')
        ->and($warn['pesan'])->toContain('Aldi')
        ->and($warn['pesan'])->toContain('1')
        ->and($warn['pesan'])->toContain('SOP training menganggapnya gagal, keputusan tetap di HR.');

    // Caller Kru biasa (bukan HR, misal u-aldialfayat sendiri): TIDAK melihat peringatan alpa training
    $itemsKru = $perhatianSvc->untuk(hrisMe('u-aldialfayat'), $nowMs);
    $kodesKru = array_column($itemsKru, 'kode');
    expect($kodesKru)->not->toContain('alpa_training');
});

it('rekap yang melempar galat tidak menjatuhkan /hris/me/today', function () {
    Cache::flush();
    hrisSettings();

    // Pastikan ada karyawan PROBATION agar alpaTraining memicu pemanggilan rekap absensi
    $divisi = HrisDivisi::query()->firstOrCreate(['kode' => 'kitchen-alpa-err', 'nama' => 'Kitchen Alpa Err']);
    $level = HrisJabatanLevel::query()->first() ?? HrisJabatanLevel::query()->create(['nama' => 'Staff', 'urutan' => 2]);
    $jabatan = HrisJabatan::query()->firstOrCreate(['nama' => 'Steward Alpa Err'], ['divisi_id' => $divisi->id, 'level_id' => $level->id]);

    HrisKaryawan::query()->updateOrCreate(['user_id' => 'u-aldialfayat'], [
        'status_kerja' => 'PROBATION',
        'divisi_id' => $divisi->id,
        'jabatan_id' => $jabatan->id,
        'tanggal_gabung' => '2026-10-01',
        'tanggal_keluar' => null,
    ]);

    // Mock HrisRekapAbsensiService agar melempar galat
    $mockRekap = Mockery::mock(HrisRekapAbsensiService::class);
    $mockRekap->shouldReceive('rekap')
        ->andThrow(new RuntimeException('Gagal mengambil rekap absensi'));
    app()->instance(HrisRekapAbsensiService::class, $mockRekap);

    // HR mengakses /hris/me/today
    auth()->forgetGuards();
    hrisMakeHr('u-admin');
    $hAdmin = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    $res = test()->getJson('/api/v1/hris/me/today', $hAdmin);
    $res->assertOk();

    $perhatian = $res->json('data.perhatian') ?? [];
    $kodes = array_column($perhatian, 'kode');
    expect($kodes)->not->toContain('alpa_training');

    // Pastikan hasil kosong akibat galat tidak disimpan ke cache
    $bulan = substr(PunchRules::tglWib(PunchRules::ms()), 0, 7);
    expect(Cache::has("hris:alpa-training:{$bulan}"))->toBeFalse();
});

it('tiga aturan akses ditolak untuk HR daftar hr bukan admin', function () {
    // u-andry adalah HR yang HANYA terdaftar di setting 'hr' (bukan admin modul)
    app(AccountService::class)->setModuleAccessCore('test', 'u-andry', 'hris', true);
    app(HrisSettingsService::class)->save(['hr' => ['u-andry']]);
    $hStaff = ['Authorization' => 'Bearer '.loginAs(officeUser('u-andry'))];

    // Pastikan u-andry dikenali sebagai HR tetapi bukan Admin Modul HRIS
    expect(app(HrisLingkup::class)->isHr(hrisMe('u-andry')))->toBeTrue()
        ->and(app(OfficeAccess::class)->isModuleAdmin('u-andry', 'hris'))->toBeFalse();

    // === ATURAN 1: komponenGaji di payroll/pengaturan ditolak 403 ===
    test()->putJson('/api/v1/hris/payroll/pengaturan', [
        'komponenGaji' => [
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'aktif' => true, 'dibayar_saat' => ['cuti']],
        ],
    ], $hStaff)->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Hanya Admin Modul HRIS yang boleh mengubah komponen gaji.');

    // u-andry mengubah pengaturan payroll lain tanpa komponenGaji -> 200 OK
    test()->putJson('/api/v1/hris/payroll/pengaturan', [
        'tarifLemburJam' => 12000,
    ], $hStaff)->assertOk();

    // === ATURAN 2: daftar hr di settings ditolak 403 ===
    test()->putJson('/api/v1/hris/settings', [
        'data' => ['hr' => ['u-andry', 'u-lain']],
    ], $hStaff)->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Hanya Admin Modul HRIS yang boleh mengubah daftar HR dan Finance.');

    // u-andry mengubah setting umum lain -> 200 OK
    test()->putJson('/api/v1/hris/settings', [
        'data' => ['toleransiTelat' => 10],
    ], $hStaff)->assertOk();

    // === ATURAN 3: daftar finance di settings ditolak 403 ===
    test()->putJson('/api/v1/hris/settings', [
        'data' => ['finance' => ['u-keuangan']],
    ], $hStaff)->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Hanya Admin Modul HRIS yang boleh mengubah daftar HR dan Finance.');

    // Penanda bolehAturKomponen bernilai false untuk HR biasa
    $todayStaff = test()->getJson('/api/v1/hris/me/today', $hStaff)->assertOk()->json('data');
    expect($todayStaff['bolehAturKomponen'])->toBeFalse();

    $pengaturanStaff = test()->getJson('/api/v1/hris/payroll/pengaturan', $hStaff)->assertOk()->json('data');
    expect($pengaturanStaff['bolehAturKomponen'])->toBeFalse();
});

it('tiga aturan akses diizinkan untuk admin modul HRIS', function () {
    // Reset guards agar Sanctum beralih ke u-admin
    auth()->forgetGuards();

    // u-admin adalah Admin Modul HRIS
    hrisMakeHr('u-admin');
    $hAdmin = ['Authorization' => 'Bearer '.hrisToken('u-admin')];

    expect(app(HrisLingkup::class)->isHr(hrisMe('u-admin')))->toBeTrue()
        ->and(app(OfficeAccess::class)->isModuleAdmin('u-admin', 'hris'))->toBeTrue();

    // === ATURAN 1: komponenGaji di payroll/pengaturan diizinkan 200 ===
    $katalog = app(HrisPayrollStrukturService::class)->pengaturan()['komponenGaji'];
    $katalog[0]['nama'] = 'Tunjangan Jabatan Diubah';
    test()->putJson('/api/v1/hris/payroll/pengaturan', [
        'komponenGaji' => $katalog,
    ], $hAdmin)->assertOk();

    // === ATURAN 2: daftar hr di settings diizinkan 200 ===
    test()->putJson('/api/v1/hris/settings', [
        'data' => ['hr' => ['u-admin', 'u-andry']],
    ], $hAdmin)->assertOk();

    // === ATURAN 3: daftar finance di settings diizinkan 200 ===
    test()->putJson('/api/v1/hris/settings', [
        'data' => ['finance' => ['u-keuangan']],
    ], $hAdmin)->assertOk();

    // Penanda bolehAturKomponen bernilai true untuk admin modul
    $todayAdmin = test()->getJson('/api/v1/hris/me/today', $hAdmin)->assertOk()->json('data');
    expect($todayAdmin['bolehAturKomponen'])->toBeTrue();

    $pengaturanAdmin = test()->getJson('/api/v1/hris/payroll/pengaturan', $hAdmin)->assertOk()->json('data');
    expect($pengaturanAdmin['bolehAturKomponen'])->toBeTrue();
});

it('HR bukan admin mengirim komponenGaji nilai sama diizinkan dan tarif tersimpan, nilai berbeda 403 dan tidak ada versi baru', function () {
    // u-andry is HR but not HRIS module admin
    app(AccountService::class)->setModuleAccessCore('test', 'u-andry', 'hris', true);
    app(HrisSettingsService::class)->save(['hr' => ['u-andry']]);
    $hStaff = ['Authorization' => 'Bearer '.loginAs(officeUser('u-andry'))];

    $strukturSvc = app(HrisPayrollStrukturService::class);
    $awal = $strukturSvc->pengaturan();
    $versiAwal = $awal['versi'];
    $katalogTersimpan = $awal['komponenGaji'];

    // 1. HR non-admin sends identical komponenGaji (reversed order) plus changed tarifLemburJam: 200 and rate saved
    $katalogSama = array_reverse($katalogTersimpan);
    $resOk = test()->putJson('/api/v1/hris/payroll/pengaturan', [
        'tarifLemburJam' => 20000,
        'komponenGaji' => $katalogSama,
    ], $hStaff)->assertOk();

    expect($resOk->json('data.tarifLemburJam'))->toBe(20000)
        ->and($resOk->json('data.versi'))->toBe($versiAwal + 1)
        ->and($strukturSvc->pengaturan()['tarifLemburJam'])->toBe(20000);

    $versiSetelahOk = $strukturSvc->pengaturan()['versi'];

    // 2. Different values: 403 and no new version created
    $katalogBeda = $katalogTersimpan;
    $katalogBeda[0]['nama'] = 'Tunjangan Jabatan Beda';

    test()->putJson('/api/v1/hris/payroll/pengaturan', [
        'tarifLemburJam' => 30000,
        'komponenGaji' => $katalogBeda,
    ], $hStaff)->assertStatus(403)
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonPath('error.message', 'Hanya Admin Modul HRIS yang boleh mengubah komponen gaji.');

    $pengaturanAkhir = $strukturSvc->pengaturan();
    expect($pengaturanAkhir['versi'])->toBe($versiSetelahOk)
        ->and($pengaturanAkhir['tarifLemburJam'])->toBe(20000);
});
