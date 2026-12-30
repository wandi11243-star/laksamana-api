<?php

use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisGajiTalentaService;
use App\Modules\Hris\Services\HrisKaryawanService;

require_once __DIR__.'/helpers.php';

/*
 * Opt-in paging on the HRIS lists: a screen asks for one page, pickers and
 * exports keep reading the whole list.
 */

function paginasiHr(): array
{
    hrisSettings();
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

it('pages the balance list, with totals over everyone and search on the server', function () {
    $h = paginasiHr();
    foreach (['u-arif' => 3, 'u-novi' => 5] as $uid => $n) {
        test()->postJson('/api/v1/hris/balances/adjust',
            ['user' => $uid, 'jenis' => 'CUTI', 'delta' => $n, 'catatan' => 'Awal'], $h)->assertOk();
    }
    $semua = test()->getJson('/api/v1/hris/balances?semua=1', $h)->assertOk()->json('data');
    $orang = count($semua);
    expect($orang)->toBeGreaterThanOrEqual(2);

    $satu = test()->getJson('/api/v1/hris/balances?semua=1&per_page=1&page=1&urut=cuti&arah=desc', $h)->assertOk();
    expect($satu->json('data'))->toHaveCount(1)
        ->and($satu->json('data.0.user_id'))->toBe('u-novi')
        ->and($satu->json('meta.total'))->toBe($orang)
        ->and($satu->json('meta.ringkasan.orang'))->toBe($orang)
        ->and($satu->json('meta.ringkasan.cuti'))->toBe(8);

    $akhir = test()->getJson("/api/v1/hris/balances?semua=1&per_page=1&page={$orang}", $h)->assertOk();
    expect($akhir->json('data'))->toHaveCount(1);
    test()->getJson('/api/v1/hris/balances?semua=1&per_page=1&page='.($orang + 1), $h)->assertOk()->assertJsonCount(0, 'data');

    $cari = test()->getJson('/api/v1/hris/balances?semua=1&page=1&q=u-arif', $h)->assertOk();
    expect($cari->json('meta.total'))->toBe(1)->and($cari->json('meta.ringkasan.orang'))->toBe($orang);

    test()->getJson('/api/v1/hris/balances?semua=1&per_page=101', $h)->assertStatus(422);
});

it('keeps a crew member to their own balance when paging', function () {
    hrisSettings();
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    $r = test()->getJson('/api/v1/hris/balances?semua=1&page=1', $h)->assertOk();
    expect($r->json('meta.total'))->toBe(1)->and($r->json('data.0.user_id'))->toBe('u-arif');
});

it('pages the payroll report and still totals the whole month', function () {
    $h = paginasiHr();
    $berkas = gajiPaginasiImpor();
    $penuh = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2025-12', $h)->assertOk()->json('data');
    $halaman = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2025-12&page=2&per_page=1', $h)->assertOk();

    expect($halaman->json('data.baris'))->toHaveCount(1)
        ->and($halaman->json('data.baris.0.nama'))->toBe('Rina Uji')
        ->and($halaman->json('data.total'))->toBe($penuh['total'])
        ->and($halaman->json('data.jumlah_orang'))->toBe(2)
        ->and($halaman->json('meta'))->toBe(['total' => 2, 'page' => 2, 'per_page' => 1])
        ->and($berkas)->toBeTrue();
});

it('pages the attendance recap and filters by name before paging', function () {
    $h = paginasiHr();
    $penuh = test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-10', $h)->assertOk()->json('data.baris');
    $orang = count($penuh);
    $r = test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-10&page=1&per_page=1&urut=alfa&arah=desc', $h)->assertOk();

    expect($r->json('meta.total'))->toBe($orang)
        ->and(count($r->json('data.baris')))->toBe(min(1, $orang))
        ->and($r->json('meta.ringkasan.alfa'))->toBe(array_sum(array_map(fn ($b) => $b['total']['alfa'], $penuh)));
    test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-10&page=1&q=tidak-ada-orang', $h)
        ->assertOk()->assertJsonCount(0, 'data.baris')->assertJsonPath('meta.total', 0);
});

it('searches requests by name or reason on the server', function () {
    $h = paginasiHr();
    test()->postJson('/api/v1/hris/balances/adjust',
        ['user' => 'u-admin', 'jenis' => 'CUTI', 'delta' => 6, 'catatan' => 'Awal'], $h)->assertOk();
    test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'CUTI', 'dari' => '2027-03-02', 'sampai' => '2027-03-02', 'alasan' => 'Acara keluarga besar'], $h)->assertSuccessful();

    test()->getJson('/api/v1/hris/requests?page=1&per_page=20&q=keluarga', $h)->assertOk()->assertJsonPath('meta.total', 1);
    test()->getJson('/api/v1/hris/requests?page=1&per_page=20&q=zzz-tidak-ada', $h)->assertOk()->assertJsonPath('meta.total', 0);
});

function gajiPaginasiImpor(): bool
{
    require_once __DIR__.'/paginasi-berkas.php';
    app(HrisGajiTalentaService::class)->simpan(hrisMe('u-admin'), paginasiBerkas(), '2025-12');

    return true;
}

it('keeps only people whose PH expires soon when asked', function () {
    $h = paginasiHr();
    $hari = now('Asia/Jakarta');
    app(HrisBalanceService::class)
        ->earn('u-arif', 'PH', 1, 'JATAH', 'uji-dekat', $hari->toDateString(), $hari->copy()->addDays(5)->toDateString(), 'uji');
    app(HrisBalanceService::class)
        ->earn('u-novi', 'PH', 1, 'JATAH', 'uji-jauh', $hari->toDateString(), $hari->copy()->addDays(60)->toDateString(), 'uji');

    $r = test()->getJson('/api/v1/hris/balances?semua=1&page=1&hangus=1', $h)->assertOk();
    expect($r->json('meta.total'))->toBe(1)
        ->and($r->json('data.0.user_id'))->toBe('u-arif')
        ->and($r->json('meta.ringkasan.hangus'))->toBe(1);
});

it('pages the Karyawan directory and counts follow-ups over every row', function () {
    $h = paginasiHr();
    $svc = app(HrisKaryawanService::class);
    foreach (['Zaki Halaman Satu', 'Zaki Halaman Dua', 'Zaki Halaman Tiga'] as $i => $nama) {
        $svc->create(['nama' => $nama, 'pin' => '4321', 'tim' => 'Bar', 'no_hp' => '08129999100'.$i], 'test');
    }

    $satu = test()->getJson('/api/v1/hris/kelola/direktori?q=zaki+halaman&jenis=karyawan&per_page=2', $h)->assertOk();
    expect($satu->json('data'))->toHaveCount(2)
        ->and($satu->json('data.0.karyawan.nama'))->toBe('Zaki Halaman Dua')
        ->and($satu->json('meta.total'))->toBe(3)
        ->and($satu->json('meta.total_karyawan'))->toBe(3)
        ->and($satu->json('meta.ringkasan.lengkapi'))->toBe(3)
        ->and($satu->json('meta.ringkasan.karyawan_aktif'))->toBeGreaterThanOrEqual(3);

    test()->getJson('/api/v1/hris/kelola/direktori?q=zaki+halaman&jenis=karyawan&per_page=2&page=2', $h)
        ->assertOk()->assertJsonCount(1, 'data');
    test()->getJson('/api/v1/hris/kelola/direktori?q=zaki+halaman&jenis=karyawan&per_page=2&page=3', $h)
        ->assertOk()->assertJsonCount(0, 'data');
    test()->getJson('/api/v1/hris/kelola/direktori?per_page=101', $h)->assertStatus(422);
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/hris/kelola/direktori', ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
});

it('pages the team-from-position preview and lists safe picks across pages', function () {
    $h = paginasiHr();
    $r = test()->getJson('/api/v1/hris/kelola/tim-otomatis?per_page=1', $h)->assertOk();
    expect(count($r->json('data.baris')))->toBeLessThanOrEqual(1)
        ->and($r->json('meta'))->toHaveKeys(['total', 'semua', 'berbeda', 'aman']);
});

it('pages the bulk salary form and counts who has no salary yet', function () {
    $h = paginasiHr();
    app(HrisKaryawanService::class)->create(['nama' => 'Zulu Massal', 'pin' => '4321', 'tim' => 'Bar', 'no_hp' => '081299991200'], 'test');

    $r = test()->getJson('/api/v1/hris/payroll/struktur/massal?q=zulu+massal&per_page=1', $h)->assertOk();
    expect($r->json('data.0.karyawan.nama'))->toBe('Zulu Massal')
        ->and($r->json('data.0.struktur'))->toBeNull()
        ->and($r->json('meta.total'))->toBe(1)
        ->and($r->json('meta.belum'))->toBeGreaterThanOrEqual(1);
    test()->getJson('/api/v1/hris/payroll/struktur/massal?per_page=101', $h)->assertStatus(422);
});

it('pages the roster summary and filters one division', function () {
    $h = paginasiHr();
    $r = test()->getJson('/api/v1/hris/kelola/roster/ringkasan?bulan=2026-12&per_page=1', $h)->assertOk();
    expect(count($r->json('data.divisi')))->toBe(1)->and($r->json('meta.total'))->toBeGreaterThan(1)->and($r->json('meta.belum'))->toBeInt();
    $kode = $r->json('data.divisi.0.kode');
    $satu = test()->getJson('/api/v1/hris/kelola/roster/ringkasan?bulan=2026-12&per_page=1&divisi='.$kode, $h)->assertOk();
    expect($satu->json('meta.total'))->toBe(1)->and($satu->json('data.divisi.0.kode'))->toBe($kode);
});

it('pages the roster grid and keeps coverage over everyone', function () {
    $h = paginasiHr();
    $semua = test()->getJson('/api/v1/hris/roster?bulan=2026-12&divisi=bar', $h)->assertOk()->json('data');
    $r = test()->getJson('/api/v1/hris/roster?bulan=2026-12&divisi=bar&per_page=1', $h)->assertOk();
    expect(count($r->json('data.kru')))->toBeLessThanOrEqual(1)->and($r->json('meta.total'))->toBe(count($semua['kru']))
        ->and($r->json('data.urutan'))->toBe(array_column($semua['kru'], 'user_id'));
});

it('pages the roster recap', function () {
    $h = paginasiHr();
    $r = test()->getJson('/api/v1/hris/roster/rekap?bulan=2026-12&divisi=bar&per_page=1', $h)->assertOk();
    expect(count($r->json('data.kru')))->toBeLessThanOrEqual(1)->and($r->json('meta.per_page'))->toBe(1);
    test()->getJson('/api/v1/hris/roster/rekap?bulan=2026-12&divisi=bar&per_page=101', $h)->assertStatus(422);
});
