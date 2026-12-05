<?php

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisRequestService;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Facade;

/*
 * Plan 024: pin the V1 hris request/balance response shapes against
 * docs/api/openapi.json components. The request pin is live — it calls the
 * real HrisRequestService::shape() on an in-memory row (the name cache is
 * preset, so no query runs) and requires its keys to equal the HrisRequest
 * component properties in order. The balance pins are static (ringkas() and
 * riwayat() need the ledger), but their required lists mirror the service
 * code they document. No DB: Eloquent gets a resolver that can only hand
 * out an unconnected Connection (date casts need its grammar), and it is
 * removed again after the live test — runs in CI.
 */

function openapiDocument(): array
{
    $doc = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/docs/api/openapi.json'), true);
    assert(is_array($doc));

    return $doc;
}

function withoutDbResolver(): void
{
    $app = new Container;
    Container::setInstance($app);
    Facade::setFacadeApplication($app);
    $app->singleton('date', fn () => new DateFactory);
    Model::setConnectionResolver(new class implements ConnectionResolverInterface
    {
        public function connection($name = null): Connection
        {
            return new Connection(static fn () => throw new RuntimeException('Unit: must not open a DB connection'));
        }

        public function getDefaultConnection(): string
        {
            return 'core';
        }

        public function setDefaultConnection($name): void {}
    });
}

function forgetDbResolver(): void
{
    (new ReflectionProperty(Model::class, 'resolver'))->setValue(null, null);
    Facade::setFacadeApplication(null);
}

function hrisShapeService(): HrisRequestService
{
    $svc = (new ReflectionClass(HrisRequestService::class))->newInstanceWithoutConstructor();
    $cache = new ReflectionProperty(HrisRequestService::class, 'namaCache');
    $cache->setValue($svc, ['u-dwipa' => 'Dwipa']);

    return $svc;
}

it('keeps diajukan_at and berubah required on the HrisRequest component', function () {
    $schema = openapiDocument()['components']['schemas']['HrisRequest'];

    expect($schema['required'])->toContain('diajukan_at', 'berubah', 'id', 'status');
});

it('matches shape() keys to the HrisRequest component properties in order', function () {
    withoutDbResolver();
    try {
        $row = new HrisPengajuan([
            'id' => '01JTEST', 'user_id' => 'u-dwipa', 'jenis' => 'CUTI',
            'tgl_mulai' => '2026-11-02', 'tgl_selesai' => '2026-11-04',
            'hari' => 3, 'alasan' => 'Keluarga',
            'lampiran_path' => null, 'lampiran_nama' => null,
            'status' => 'MENUNGGU',
            'head_oleh' => '', 'head_at' => 0, 'head_nota' => '',
            'hrd_oleh' => '', 'hrd_at' => 0, 'hrd_nota' => '',
        ]);
        $row->version = 1;
        $row->created_at = Carbon::parse('2026-10-20 10:00:00+07:00');

        $shape = hrisShapeService()->shape($row);
        $props = array_keys(openapiDocument()['components']['schemas']['HrisRequest']['properties']);

        expect(array_keys($shape))->toBe($props)
            ->and($shape['diajukan_at'])->toBe($row->created_at->timestamp * 1000)
            ->and($shape['nama'])->toBe('Dwipa')
            ->and($shape['berubah'])->toBe(1);
    } finally {
        forgetDbResolver();
    }
});

it('pins the payroll components to the service structures', function () {
    // Mirrors HrisLemburService::shape() / HrisKlaimService::shape() key
    // order, HrisPayrollStrukturService::DEFAULT_PENGATURAN (+ versi) and
    // ::petakan(), plus HrisPayrollRunService::potret()/bentuk*/rapel and
    // HrisSlipService::laporan() keys. Static pins (same pattern as the
    // balance pins): the shapes need the ledger/run tables, so the test
    // locks the required lists and key order they document.
    $schemas = openapiDocument()['components']['schemas'];

    expect($schemas['HrisLembur']['required'])->toBe(
        ['id', 'user_id', 'nama', 'tanggal', 'mulai', 'selesai', 'jam',
            'tarif_per_jam', 'nominal', 'alasan', 'pra_setuju', 'dispensasi', 'status',
            'bulan_run', 'disetujui_kepala_oleh', 'disetujui_hr_oleh',
            'diajukan_at', 'berubah'])
        ->and(array_keys($schemas['HrisLembur']['properties']))
        ->toBe($schemas['HrisLembur']['required'])
        ->and($schemas['HrisKlaim']['required'])->toBe(
            ['id', 'user_id', 'nama', 'tanggal', 'kategori', 'nominal',
                'struk_nama', 'ada_struk', 'struk_url', 'status', 'bulan_run', 'plafon', 'diajukan_at',
                'berubah'])
        ->and(array_keys($schemas['HrisKlaim']['properties']))
        ->toBe($schemas['HrisKlaim']['required'])
        ->and($schemas['HrisPayrollPengaturan']['required'])->toBe(
            ['versi', 'tarifLemburJam', 'maksLemburJamHari', 'pembagiJam',
                'overtimeLeaveJam', 'overtimeLeaveBerlakuBulan', 'hariKerjaSebulan', 'pembulatan', 'pergantianGaji',
                'plafonKlaim', 'thrHMinus', 'bankUtama', 'daftarBank', 'dendaProbation',
                'pajakAktif', 'bpjsAktif', 'jabatanEligible', 'terPerTahun', 'bpjsPerTahun', 'komponenGaji'])
        ->and($schemas['HrisGajiStruktur']['required'])->toBe(
            ['user_id', 'pokok', 'tunjangan', 'bank_nama', 'bank_no', 'npwp',
                'ptkp', 'probation'])
        ->and($schemas['HrisPayrollRun']['required'])->toBe(
            ['bulan', 'status', 'sidik_draf', 'disetujui_finance',
                'disetujui_finance_oleh', 'catatan_finance', 'kunci_oleh', 'persetujuan', 'peran_saya'])
        ->and($schemas['HrisPayrollDraf']['required'])->toBe(
            ['bulan', 'status', 'sidik_draf', 'disetujui_finance',
                'disetujui_finance_oleh', 'catatan_finance', 'kunci_oleh', 'persetujuan', 'peran_saya', 'baris', 'total_thp',
                'jumlah_baris', 'hadir_otomatis'])
        ->and($schemas['HrisPayrollSlip']['required'])->toBe(
            ['bulan', 'user_id', 'nama', 'bank_nama', 'bank_no', 'pokok',
                'tunjangan_jabatan', 'transport_makan', 'tunjangan_kehadiran',
                'komponen',
                'lembur_jam', 'lembur', 'thr', 'rapel', 'tunjangan_pajak',
                'klaim', 'bruto_pajak', 'upah_bpjs', 'pph_ter',
                'bpjs_karyawan', 'bpjs_perusahaan', 'denda_telat',
                'denda_alpa', 'thp', 'hadir', 'hari_kerja', 'hari_dibayar',
                'telat_kali', 'alpa_hari', 'sumber_hadir', 'rincian_hadir',
                'uang_makan', 'hari_makan', 'masa_kerja_bulan', 'versi_pengaturan',
                'tambahan', 'potongan_lain', 'total_tambahan', 'total_potongan_lain',
                'jabatan', 'divisi'])
        // pergantian_gaji is the one optional key: only a slip paid in two packages carries it.
        ->and(array_keys($schemas['HrisPayrollSlip']['properties']))
        ->toBe([...$schemas['HrisPayrollSlip']['required'], 'pergantian_gaji'])
        ->and($schemas['HrisPayrollSlip']['properties']['pergantian_gaji']['required'])->toBe(['tanggal'])
        ->and($schemas['HrisPayrollRapel']['required'])->toBe(
            ['bulan_sumber', 'bulan_target', 'user_id', 'selisih', 'id'])
        ->and($schemas['HrisPayrollLaporan']['required'])->toBe(
            ['bulan', 'divisi', 'baris', 'jumlah_orang', 'total']);
});

it('pins the balance summary and mutation components to the service structures', function () {
    // Mirrors HrisBalanceService::ringkas() (PH.saldo/hangus_dekat,
    // CUTI.saldo/jatah_tahunan) and ::riwayat() row keys.
    $schemas = openapiDocument()['components']['schemas'];

    expect($schemas['HrisBalanceSummary']['required'])->toBe(['PH', 'CUTI'])
        ->and($schemas['HrisBalanceSummary']['properties']['PH']['required'])->toBe(['saldo', 'hangus_dekat'])
        ->and($schemas['HrisBalanceSummary']['properties']['CUTI']['required'])->toBe(['saldo', 'jatah_tahunan'])
        ->and($schemas['HrisBalanceMutation']['required'])
        ->toBe(['id', 'tanggal', 'jenis', 'delta', 'sumber', 'catatan', 'kedaluwarsa'])
        ->and($schemas['HrisBalanceRow']['required'])->toBe(['user_id', 'nama', 'PH', 'CUTI']);
});

it('pins HrisDirektoriItem to HrisKaryawanService::bentukDirektori with strict five-key allowlist', function () {
    withoutDbResolver();
    try {
        $schema = openapiDocument()['components']['schemas']['HrisDirektoriItem'];
        $svc = (new ReflectionClass(HrisKaryawanService::class))->newInstanceWithoutConstructor();

        $row = new HrisKaryawan(['id' => '01JDIRTEST', 'user_id' => 'u-dwipa']);
        $row->setRelation('jabatan', new HrisJabatan(['nama' => 'Barista', 'aktif' => true]));
        $row->setRelation('divisi', new HrisDivisi(['nama' => 'Bar', 'aktif' => true]));

        $shape = $svc->bentukDirektori($row, 'Dwipa', '081200001111');
        $kosong = new HrisKaryawan(['id' => '01JDIRKOSONG', 'user_id' => 'u-kosong']);
        $kosong->setRelation('jabatan', null);
        $kosong->setRelation('divisi', null);
        $shapeKosong = $svc->bentukDirektori($kosong, 'Tanpa Posisi');

        expect($schema['additionalProperties'])->toBeFalse()
            ->and($schema['required'])->toBe(['id', 'nama', 'jabatan', 'divisi', 'noHp'])
            ->and(array_keys($schema['properties']))->toBe(['id', 'nama', 'jabatan', 'divisi', 'noHp'])
            ->and(array_keys($shape))->toBe(['id', 'nama', 'jabatan', 'divisi', 'noHp'])
            ->and($shape)->toBe(['id' => '01JDIRTEST', 'nama' => 'Dwipa', 'jabatan' => 'Barista', 'divisi' => 'Bar', 'noHp' => '081200001111'])
            ->and($shapeKosong)->toBe(['id' => '01JDIRKOSONG', 'nama' => 'Tanpa Posisi', 'jabatan' => null, 'divisi' => null, 'noHp' => null]);
    } finally {
        forgetDbResolver();
    }
});

it('pins the mid-month salary change contract: setting, perubahan body, draft warning, simulation scope', function () {
    $doc = openapiDocument();
    $pengaturan = $doc['components']['schemas']['HrisPayrollPengaturan']['properties']['pergantianGaji'];
    $perubahan = $doc['paths']['/api/v1/hris/payroll/struktur/{user_id}/perubahan']['post'];
    $body = $perubahan['requestBody']['content']['application/json']['schema'];

    expect($pengaturan['enum'])->toBe(HrisPayrollStrukturService::PERGANTIAN_GAJI)
        ->and(HrisPayrollStrukturService::DEFAULT_PENGATURAN['pergantianGaji'])->toBe('prorata')
        ->and(array_keys($doc['paths']['/api/v1/hris/payroll/pengaturan']['put']['requestBody']['content']['application/json']['schema']['properties']))
        ->toContain('pergantianGaji')
        ->and($body['required'])->toBe(['berlaku_bulan', 'pokok'])
        ->and($body['properties']['berlaku_tanggal']['type'])->toBe(['string', 'null'])
        ->and($perubahan['summary'])->toContain('berlaku_tanggal')
        ->and($doc['components']['schemas']['HrisPayrollDraf']['properties']['peringatan']['description'])
        ->toContain('pergantian_gaji[]')->toContain('pergantian_gaji_tertahan')
        ->and($doc['paths']['/api/v1/hris/payroll/struktur/simulasi']['post']['summary'])->toContain('one package only');
});
