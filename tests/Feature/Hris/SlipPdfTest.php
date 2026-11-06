<?php

use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisSlipService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

@ini_set('memory_limit', '512M');

function pdfSlipSiap(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();

    $divisi = HrisDivisi::query()->where('kode', 'uji-bar')->first();
    $level = HrisJabatanLevel::query()->first() ?? HrisJabatanLevel::query()->create(['nama' => 'Staff', 'urutan' => 2]);
    $jabatan = HrisJabatan::query()->firstOrCreate(
        ['nama' => 'Barista Uji'],
        ['divisi_id' => $divisi?->id, 'level_id' => $level->id]
    );
    HrisKaryawan::query()->where('user_id', $orang['Andi Uji'])->update(['jabatan_id' => $jabatan->id]);

    return [
        'orang' => $orang,
        'hr' => $hr,
        'finance' => $finance,
    ];
}

function pdfKunciBulan(string $bulan, array $orang, string $hrId): void
{
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe($hrId), $bulan, ['baris' => Skenario::barisHr($orang)]);
    hrisSetujuFinance($bulan);
    $svc->kunci(hrisMe($hrId), $bulan);
}

it('pemilik 200 dan benar-benar diawali %PDF dengan header aman', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    pdfKunciBulan($bulan, $orang, $hr);

    $andiId = $orang['Andi Uji'];
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];

    $res = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}", $hAndi);
    $res->assertOk();
    $res->assertHeader('Content-Type', 'application/pdf');
    $res->assertHeader('Content-Disposition', "attachment; filename=\"slip-gaji-{$bulan}.pdf\"");
    expect($res->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $res->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($res->getContent())->toStartWith('%PDF');
});

it('kru lain ditolak 403 dengan envelope JSON saat mengunduh slip orang lain', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    pdfKunciBulan($bulan, $orang, $hr);

    $andiId = $orang['Andi Uji'];
    $belaId = $orang['Bela Uji'];
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];

    $res = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}&user_id={$belaId}", $hAndi);
    $res->assertStatus(403);
    $res->assertHeader('Content-Type', 'application/json');
    expect($res->json('error.code'))->toBe('forbidden');
});

it('HR dan Finance boleh mengunduh slip siapa saja', function () {
    ['orang' => $orang, 'hr' => $hr, 'finance' => $finance] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    pdfKunciBulan($bulan, $orang, $hr);

    $andiId = $orang['Andi Uji'];
    $hHr = ['Authorization' => 'Bearer '.hrisToken($hr)];

    // HR
    $resHr = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}&user_id={$andiId}", $hHr);
    $resHr->assertOk();
    expect($resHr->getContent())->toStartWith('%PDF');

    // Finance (reset cached user guard)
    auth()->forgetGuards();
    $hFinance = ['Authorization' => 'Bearer '.hrisToken($finance)];
    $resFin = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}&user_id={$andiId}", $hFinance);
    $resFin->assertOk();
    expect($resFin->getContent())->toStartWith('%PDF');
});

it('slip tidak ada memulangkan 404 not_found dengan envelope JSON', function () {
    ['orang' => $orang] = pdfSlipSiap();
    $andiId = $orang['Andi Uji'];
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];

    // Bulan tanpa run
    $res = test()->get('/api/v1/hris/slip/pdf?bulan=2025-01', $hAndi);
    $res->assertStatus(404);
    $res->assertHeader('Content-Type', 'application/json');
    expect($res->json('error.code'))->toBe('not_found');
});

it('tanpa token memulangkan 401', function () {
    $res = test()->get('/api/v1/hris/slip/pdf?bulan=2026-10');
    $res->assertStatus(401);
});

it('audit tercatat slip_diunduh tanpa nominal', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    pdfKunciBulan($bulan, $orang, $hr);

    $andiId = $orang['Andi Uji'];
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];

    test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}", $hAndi)->assertOk();

    $audit = HrisAudit::query()
        ->where('aksi', 'slip_diunduh')
        ->where('ref_tipe', 'hris_payroll_slip')
        ->where('ref_id', $bulan)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit->data)->toBe(['bulan' => $bulan, 'user_id' => $andiId]);
    expect(json_encode($audit->data))->not->toMatch('/[0-9]{5,}/');
});

it('run belum terkunci tidak menghasilkan PDF (404)', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;

    // Baru susun draf, belum dikunci
    app(HrisPayrollRunService::class)->susun(hrisMe($hr), $bulan, ['baris' => Skenario::barisHr($orang)]);

    $andiId = $orang['Andi Uji'];
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];

    $res = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}", $hAndi);
    $res->assertStatus(404);
    expect($res->json('error.code'))->toBe('not_found');
});

it('sidik_draf tidak berubah oleh jabatan dan divisi', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    $svc = app(HrisPayrollRunService::class);

    $draf1 = $svc->susun(hrisMe($hr), $bulan, ['baris' => Skenario::barisHr($orang)]);
    $sidik1 = (string) $draf1['sidik_draf'];
    expect($sidik1)->not->toBeEmpty();

    // Mutasi jabatan dan divisi karyawan di database
    $andiId = $orang['Andi Uji'];
    $k = HrisKaryawan::query()->where('user_id', $andiId)->firstOrFail();
    $divisiBaru = HrisDivisi::query()->firstOrCreate(['kode' => 'baru-div', 'nama' => 'Baru Div']);
    $level = HrisJabatanLevel::query()->first() ?? HrisJabatanLevel::query()->create(['nama' => 'Staff', 'urutan' => 2]);
    $jabatanBaru = HrisJabatan::query()->firstOrCreate(['nama' => 'Baru Jab'], ['divisi_id' => $divisiBaru->id, 'level_id' => $level->id]);
    $k->update([
        'divisi_id' => $divisiBaru->id,
        'jabatan_id' => $jabatanBaru->id,
    ]);

    // Susun ulang setelah jabatan dan divisi berubah: sidik_draf tetap sama
    $draf2 = $svc->susun(hrisMe($hr), $bulan, ['baris' => Skenario::barisHr($orang)]);
    expect((string) $draf2['sidik_draf'])->toBe($sidik1);
});

it('jabatan dan divisi tersimpan saat kunci run dan muncul di respons JSON slip', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;

    $andiId = $orang['Andi Uji'];
    $k = HrisKaryawan::query()->where('user_id', $andiId)->firstOrFail();
    $jabatanNama = $k->jabatan?->nama;
    $divisiNama = $k->divisi?->nama;
    expect($jabatanNama)->not->toBeNull();

    pdfKunciBulan($bulan, $orang, $hr);

    $slipModel = HrisPayrollSlip::query()->where('user_id', $andiId)->firstOrFail();
    expect($slipModel->isi)->toHaveKeys(['jabatan', 'divisi']);
    expect($slipModel->isi['jabatan'])->toBe($jabatanNama);
    expect($slipModel->isi['divisi'])->toBe($divisiNama);

    // Cek respons JSON
    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];
    $json = test()->getJson("/api/v1/hris/slip?bulan={$bulan}", $hAndi)->assertOk()->json('data');
    expect($json['jabatan'])->toBe($jabatanNama);
    expect($json['divisi'])->toBe($divisiNama);
});

it('slip lama tanpa keduanya tetap menghasilkan PDF tanpa mengambil nilai dari data karyawan sekarang', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = '2026-09';

    // Buat run terkunci dengan slip lama (tanpa key jabatan dan divisi)
    $run = HrisPayrollRun::query()->create([
        'bulan' => $bulan,
        'status' => 'TERKUNCI',
        'sidik_draf' => 'old_hash',
        'setuju_finance' => true,
        'disetujui_finance_oleh' => 'Finance',
        'kunci_oleh' => 'Owner',
    ]);

    $andiId = $orang['Andi Uji'];
    $karyawan = HrisKaryawan::query()->where('user_id', $andiId)->first();
    expect($karyawan?->jabatan?->nama)->not->toBeNull();
    $jabatanSekarang = (string) $karyawan->jabatan->nama;
    $divisiSekarang = (string) $karyawan->divisi->nama;

    $isiLama = [
        'bulan' => $bulan, 'user_id' => $andiId, 'nama' => 'Andi Uji',
        'bank_nama' => 'BCA', 'bank_no' => '1234567890',
        'pokok' => 2700000, 'tunjangan_jabatan' => 0, 'transport_makan' => 500000,
        'tunjangan_kehadiran' => 0, 'lembur_jam' => 0, 'lembur' => 0,
        'thr' => 0, 'rapel' => 0, 'tunjangan_pajak' => 0, 'klaim' => 0,
        'bruto_pajak' => 3200000, 'upah_bpjs' => 2700000, 'pph_ter' => 0,
        'bpjs_karyawan' => ['kesehatan' => 0, 'jht' => 0, 'jp' => 0, 'total' => 0],
        'bpjs_perusahaan' => ['total' => 0],
        'denda_telat' => 0, 'denda_alpa' => 0, 'thp' => 3200000,
        'hadir' => 26, 'hari_kerja' => 26, 'hari_dibayar' => 26,
        'telat_kali' => 0, 'alpa_hari' => 0, 'sumber_hadir' => 'manual',
        'rincian_hadir' => [], 'uang_makan' => 25000, 'hari_makan' => 20,
        'masa_kerja_bulan' => 5, 'versi_pengaturan' => 1,
        'tambahan' => [], 'potongan_lain' => [], 'total_tambahan' => 0, 'total_potongan_lain' => 0,
        // TIDAK ADA jabatan dan divisi
    ];

    HrisPayrollSlip::query()->create([
        'run_id' => $run->id,
        'user_id' => $andiId,
        'isi' => $isiLama,
    ]);

    $hAndi = ['Authorization' => 'Bearer '.hrisToken($andiId)];
    $res = test()->get("/api/v1/hris/slip/pdf?bulan={$bulan}", $hAndi);
    $res->assertOk();
    expect($res->getContent())->toStartWith('%PDF');

    // JSON slip juga tidak mengambil jabatan & divisi dari record karyawan sekarang
    $json = test()->getJson("/api/v1/hris/slip?bulan={$bulan}", $hAndi)->assertOk()->json('data');
    expect($json['jabatan'] ?? null)->toBeNull();
    expect($json['divisi'] ?? null)->toBeNull();

    // Pastikan bahwa pada render view dari data beku slip lama, baris posisi karyawan sekarang tidak muncul
    $service = app(HrisSlipService::class);
    $pdfBytes = $service->buatPdfSlip($isiLama, $bulan);
    expect($pdfBytes)->toStartWith('%PDF');

    $html = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Andi Uji',
        'posisiTeks' => '',
        'masaKerjaBulan' => 5,
        'labelBulan' => 'September 2026',
        'labelBulanKapital' => 'SEPTEMBER 2026',
        'bank_nama' => 'BCA',
        'bank_no' => '1234567890',
        'thp' => 3200000,
        'thpRupiah' => 'Rp3.200.000',
        'terbilang' => 'Tiga Juta Dua Ratus Ribu Rupiah',
        'totalKotor' => 3200000,
        'totalKotorRupiah' => 'Rp3.200.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => 26,
        'hadir' => 26,
        'hariMakan' => 20,
        'lemburJam' => 0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'pokok' => 2700000,
        'pokokRupiah' => 'Rp2.700.000',
        'tunjanganJabatan' => 0,
        'tunjanganJabatanRupiah' => 'Rp0',
        'transportMakan' => 500000,
        'transportMakanRupiah' => 'Rp500.000',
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
        'daftarTambahan' => [],
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'dendaTelat' => 0,
        'dendaTelatRupiah' => 'Rp0',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    // Tidak boleh memuat teks posisi apa pun
    expect($html)->not->toContain($jabatanSekarang);
    expect($html)->not->toContain($divisiSekarang);
    // Kartu potongan hilang karena total potongan 0
    expect($html)->not->toContain('KOMPONEN POTONGAN &amp; KEWAJIBAN');
});

it('uji konten HTML Blade: nama ter-escape, baris nol tidak tampil, teks dilarang tidak ada', function () {
    $namaPanjangXss = '<script>alert("xss")</script> & "Kru" B\'A';
    $html = view('hris.slip-gaji', [
        'logo' => 'data:image/jpeg;base64,TEST',
        'nama' => $namaPanjangXss,
        'posisiTeks' => 'Senior Waiter & Bartender',
        'masaKerjaBulan' => 12,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => 'BCA',
        'bank_no' => '1234567890',
        'thp' => 3000000,
        'thpRupiah' => 'Rp3.000.000',
        'terbilang' => 'Tiga Juta Rupiah',
        'totalKotor' => 3000000,
        'totalKotorRupiah' => 'Rp3.000.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => 26,
        'hadir' => 26,
        'hariMakan' => 20,
        'lemburJam' => 0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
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
        'daftarTambahan' => [],
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'dendaTelat' => 0,
        'dendaTelatRupiah' => 'Rp0',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    // 1. Nama ter-escape (tidak ada tag <script> mentah)
    expect($html)->not->toContain('<script>alert("xss")</script>');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;');

    // 2. Baris bernilai nol tidak tampil
    expect($html)->not->toContain('Tunjangan Jabatan');
    expect($html)->not->toContain('Transport + Uang Makan');
    expect($html)->not->toContain('Tunjangan Kehadiran');
    expect($html)->not->toContain('Upah Lembur');
    expect($html)->not->toContain('Reimbursement Klaim');
    expect($html)->not->toContain('Tunjangan Hari Raya');
    expect($html)->not->toContain('Rapel Koreksi');
    expect($html)->not->toContain('PPh 21');
    expect($html)->not->toContain('BPJS Kesehatan');
    expect($html)->not->toContain('BPJS Ketenagakerjaan');
    expect($html)->not->toContain('Denda Keterlambatan');
    expect($html)->not->toContain('Denda Alpa');

    // 3. Kartu potongan hilang karena total potongan nol
    expect($html)->not->toContain('KOMPONEN POTONGAN &amp; KEWAJIBAN');

    // 4. Teks dilarang tidak muncul (Dokumen Sah, VERIF, Soekarno, KRU-, Jadwal Pembayaran)
    expect($html)->not->toContain('Dokumen Sah');
    expect($html)->not->toContain('VERIF');
    expect($html)->not->toContain('Soekarno');
    expect($html)->not->toContain('KRU-');
    expect($html)->not->toContain('Jadwal Pembayaran');

    // 5. Teks wajib
    expect($html)->toContain('Laksamana Muda');
    expect($html)->toContain('COFFEE &amp; LIVE SPACE');
    expect($html)->toContain('Dokumen ini dibuat oleh sistem HRIS Laksamana Muda.');
    expect($html)->toContain('Dicetak: 06 Nov 2026 14.00 WIB');
});

it('terbilang menghitung nominal THP dengan benar', function () {
    expect(HrisSlipService::terbilang(0))->toBe('Nol Rupiah');
    expect(HrisSlipService::terbilang(1000))->toBe('Seribu Rupiah');
    expect(HrisSlipService::terbilang(1500))->toBe('Seribu Lima Ratus Rupiah');
    expect(HrisSlipService::terbilang(100000))->toBe('Seratus Ribu Rupiah');
    expect(HrisSlipService::terbilang(3000000))->toBe('Tiga Juta Rupiah');
    expect(HrisSlipService::terbilang(3450000))->toBe('Tiga Juta Empat Ratus Lima Puluh Ribu Rupiah');
    expect(HrisSlipService::terbilang(4315000))->toBe('Empat Juta Tiga Ratus Lima Belas Ribu Rupiah');
    expect(HrisSlipService::terbilang(5174000))->toBe('Lima Juta Seratus Tujuh Puluh Empat Ribu Rupiah');
    expect(HrisSlipService::terbilang(1000000000))->toBe('Satu Miliar Rupiah');
});

it('kasus THP dibulatkan menampilkan Pembulatan dan kotor - potongan = THP', function () {
    $service = app(HrisSlipService::class);
    // Unrounded: 3.000.000 - 50.000 = 2.950.000. Frozen thp: 2.949.950 (pembulatan = -50)
    $isi = [
        'nama' => 'Budi Uji',
        'pokok' => 3000000,
        'denda_telat' => 50000,
        'thp' => 2949950,
    ];
    $pdf = $service->buatPdfSlip($isi, '2026-10');
    expect($pdf)->toStartWith('%PDF');

    // Test view rendering with pembulatan negative
    $html = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Budi Uji',
        'posisiTeks' => '',
        'masaKerjaBulan' => 0,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => '',
        'bank_no' => '',
        'thp' => 2949950,
        'thpRupiah' => 'Rp2.949.950',
        'terbilang' => HrisSlipService::terbilang(2949950),
        'totalKotor' => 2999950,
        'totalKotorRupiah' => 'Rp2.999.950',
        'totalPotongan' => 50000,
        'totalPotonganRupiah' => 'Rp50.000',
        'hariKerja' => 26,
        'hadir' => 26,
        'hariMakan' => 0,
        'lemburJam' => 0,
        'lemburJamTeks' => '0',
        'telatKali' => 1,
        'alpaHari' => 0,
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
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
        'pembulatan' => -50,
        'pembulatanRupiah' => '-Rp50',
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 0,
        'bpjsKesehatanRupiah' => 'Rp0',
        'bpjsKetenagakerjaan' => 0,
        'bpjsKetenagakerjaanRupiah' => 'Rp0',
        'bpjsLain' => 0,
        'bpjsLainRupiah' => 'Rp0',
        'dendaTelat' => 50000,
        'dendaTelatRupiah' => 'Rp50.000',
        'dendaAlpa' => 0,
        'dendaAlpaRupiah' => 'Rp0',
        'dendaLain' => 0,
        'dendaLainRupiah' => 'Rp0',
        'daftarPotonganLain' => [],
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    expect($html)->toContain('Pembulatan');
    expect($html)->toContain('-Rp50');
    expect($html)->toContain('Kotor <strong>Rp2.999.950</strong> &minus; Potongan <strong>Rp50.000</strong>');
    expect(2999950 - 50000)->toBe(2949950);
});

it('kasus tanpa selisih tidak menampilkan Pembulatan', function () {
    $html = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Budi Uji',
        'posisiTeks' => '',
        'masaKerjaBulan' => 0,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => '',
        'bank_no' => '',
        'thp' => 3000000,
        'thpRupiah' => 'Rp3.000.000',
        'terbilang' => HrisSlipService::terbilang(3000000),
        'totalKotor' => 3000000,
        'totalKotorRupiah' => 'Rp3.000.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => 26,
        'hadir' => 26,
        'hariMakan' => 0,
        'lemburJam' => 0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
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
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    expect($html)->not->toContain('Pembulatan');
});

it('slip dari siklus SkenarioSiklusGaji untuk tiap orang |pembulatan| < 100 pada mode ratusan', function () {
    ['orang' => $orang, 'hr' => $hr] = pdfSlipSiap();
    $bulan = Skenario::BULAN;
    pdfKunciBulan($bulan, $orang, $hr);

    $runService = app(HrisPayrollRunService::class);
    $slipService = app(HrisSlipService::class);

    foreach ($orang as $nama => $uid) {
        $isi = $runService->slipBeku($bulan, $uid);
        expect($isi)->not->toBeNull();

        $subtotalKotor = (int) ($isi['pokok'] ?? 0)
            + (int) ($isi['tunjangan_jabatan'] ?? 0)
            + (int) ($isi['transport_makan'] ?? 0)
            + (int) ($isi['tunjangan_kehadiran'] ?? 0)
            + (int) ($isi['lembur'] ?? 0)
            + (int) ($isi['klaim'] ?? 0)
            + (int) ($isi['thr'] ?? 0)
            + (int) ($isi['tunjangan_pajak'] ?? 0)
            + (int) ($isi['rapel'] ?? 0)
            + (int) ($isi['bonus'] ?? 0);

        foreach ($isi['tambahan'] ?? [] as $tb) {
            $subtotalKotor += (int) ($tb['nominal'] ?? 0);
        }

        $bpjsKaryawan = is_array($isi['bpjs_karyawan'] ?? null) ? $isi['bpjs_karyawan'] : [];
        $totalPotongan = (int) ($isi['pph_ter'] ?? 0)
            + (int) ($bpjsKaryawan['kesehatan'] ?? 0)
            + (int) (($bpjsKaryawan['jht'] ?? 0) + ($bpjsKaryawan['jp'] ?? 0))
            + (int) ($isi['denda_telat'] ?? 0)
            + (int) ($isi['denda_alpa'] ?? 0);

        foreach ($isi['potongan_lain'] ?? [] as $pt) {
            $totalPotongan += (int) ($pt['nominal'] ?? 0);
        }

        $thp = (int) $isi['thp'];
        $pembulatan = $thp - ($subtotalKotor - $totalPotongan);

        // Mode ratusan: pembulatan selisih harus lebih kecil dari 100
        expect(abs($pembulatan))->toBeLessThan(100);

        // Buat PDF slip berhasil
        $pdf = $slipService->buatPdfSlip($isi, $bulan);
        expect($pdf)->toStartWith('%PDF');
    }
});

it('format hari kerja, kehadiran, dan lembur mendukung pecahan koma dan kotak hilang bila tanpa hari_kerja', function () {
    expect(HrisSlipService::formatAngka(26))->toBe('26');
    expect(HrisSlipService::formatAngka(26.0))->toBe('26');
    expect(HrisSlipService::formatAngka(25.5))->toBe('25,5');
    expect(HrisSlipService::formatJam(8.5))->toBe('8,5');
    expect(HrisSlipService::formatJam(8.0))->toBe('8');
    expect(HrisSlipService::formatJam(8))->toBe('8');

    // Kotak hari_kerja tidak tampil jika tidak ada kuncinya
    $isiTanpaHariKerja = [
        'nama' => 'Budi Kru',
        'pokok' => 3000000,
        'thp' => 3000000,
        'hadir' => 25.5,
        'lembur_jam' => 8.5,
    ];
    $service = app(HrisSlipService::class);
    $pdfBytes = $service->buatPdfSlip($isiTanpaHariKerja, '2026-10');
    expect($pdfBytes)->toStartWith('%PDF');

    // Cek pada view langsung
    $htmlTanpa = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Budi Kru',
        'posisiTeks' => '',
        'masaKerjaBulan' => 0,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => '',
        'bank_no' => '',
        'thp' => 3000000,
        'thpRupiah' => 'Rp3.000.000',
        'terbilang' => HrisSlipService::terbilang(3000000),
        'totalKotor' => 3000000,
        'totalKotorRupiah' => 'Rp3.000.000',
        'totalPotongan' => 0,
        'totalPotonganRupiah' => 'Rp0',
        'hariKerja' => null,
        'hariKerjaTeks' => null,
        'hadir' => 25.5,
        'hadirTeks' => '25,5',
        'hariMakan' => 0,
        'lemburJam' => 8.5,
        'lemburJamTeks' => '8,5',
        'telatKali' => 0,
        'alpaHari' => 0,
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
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
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    expect($htmlTanpa)->not->toContain('Hari Kerja</div>');
    expect($htmlTanpa)->toContain('25,5 Hari');
    expect($htmlTanpa)->toContain('8,5 Jam');
    expect($htmlTanpa)->not->toContain('25.5 Hari');
    expect($htmlTanpa)->not->toContain('8.5 Jam');
});

it('template tidak memuat persentase tetap seperti (1%) pada BPJS Kesehatan', function () {
    $html = view('hris.slip-gaji', [
        'logo' => '',
        'nama' => 'Uji BPJS',
        'posisiTeks' => '',
        'masaKerjaBulan' => 0,
        'labelBulan' => 'Oktober 2026',
        'labelBulanKapital' => 'OKTOBER 2026',
        'bank_nama' => '',
        'bank_no' => '',
        'thp' => 2950000,
        'thpRupiah' => 'Rp2.950.000',
        'terbilang' => HrisSlipService::terbilang(2950000),
        'totalKotor' => 3000000,
        'totalKotorRupiah' => 'Rp3.000.000',
        'totalPotongan' => 50000,
        'totalPotonganRupiah' => 'Rp50.000',
        'hariKerja' => 26,
        'hariKerjaTeks' => '26',
        'hadir' => 26,
        'hadirTeks' => '26',
        'hariMakan' => 0,
        'lemburJam' => 0,
        'lemburJamTeks' => '0',
        'telatKali' => 0,
        'alpaHari' => 0,
        'pokok' => 3000000,
        'pokokRupiah' => 'Rp3.000.000',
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
        'pembulatan' => 0,
        'pembulatanRupiah' => 'Rp0',
        'pphTer' => 0,
        'pphTerRupiah' => 'Rp0',
        'bpjsKesehatan' => 50000,
        'bpjsKesehatanRupiah' => 'Rp50.000',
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
        'waktuCetak' => '06 Nov 2026 14.00 WIB',
    ])->render();

    expect($html)->toContain('BPJS Kesehatan');
    expect($html)->not->toContain('BPJS Kesehatan (1%)');
    expect($html)->not->toContain('(1%)');
});
