<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisDivisiService;
use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisShiftService;
use App\Modules\Jadwal\Services\JadwalService;

require_once __DIR__.'/helpers.php';

function rekapHr(): array
{
    app(HrisImporKaryawanService::class)->impor('test');
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

it('returns the monthly day grid with ALFA and present days matching meal attendance dates', function () {
    $headers = rekapHr();
    $uid = hrisBarCrew();
    expect($uid)->not->toBeNull();
    hrisClearMonth($uid, '2026-09');
    hrisPlantShift($uid, '2026-09-02', 'PAGI', '08:00', '17:00');
    $r = test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-09', $headers)->assertOk()->json('data');
    $line = collect($r['baris'])->firstWhere('user_id', $uid);
    expect($r)->toHaveKeys(['bulan', 'terkunci', 'dikunci_oleh', 'dikunci_at', 'tanggal', 'baris'])
        ->and($r['tanggal'])->toHaveCount(30)->and($line['hari']['2026-09-02']['status'])->toBe('ALFA')
        ->and($line['total']['hadir'])->toBe(count(app(HrisMealService::class)->hadirDates($uid, '2026-09')));
});

it('lets a valid MASUK override schedule and holidays and counts one work date', function () {
    rekapHr();
    $uid = hrisBarCrew();
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => '2026-09-03', 'arah' => 'MASUK', 'blok' => 1,
        'status' => 'VALID', 'waktu' => hrisMs(2026, 9, 3, 8, 20), 'shift_mulai' => '08:00', 'info' => ['telat_menit' => 15]]);
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => '2026-09-03', 'arah' => 'PULANG', 'blok' => 1,
        'status' => 'VALID', 'waktu' => hrisMs(2026, 9, 3, 17, 0), 'shift_mulai' => '08:00']);
    $r = app(HrisRekapAbsensiService::class)->rekap('2026-09');
    $line = collect($r['baris'])->firstWhere('user_id', $uid);
    expect($line['hari']['2026-09-03']['status'])->toBe('TELAT')
        ->and($line['hari']['2026-09-03']['telat_menit'])->toBe(15)
        ->and($line['total']['hadir'])->toBe(count(app(HrisMealService::class)->hadirDates($uid, '2026-09')));
});

it('keeps holidays as workdays for rostered shift crew and libur for nonshift staff', function () {
    rekapHr();
    $uid = hrisBarCrew();
    expect($uid)->not->toBeNull();
    hrisClearMonth($uid, '2026-09');
    hrisPlantShift($uid, '2026-09-04', 'PAGI', '08:00', '17:00');
    hrisHoliday('2026-09-04');
    $r = app(HrisRekapAbsensiService::class)->rekap('2026-09');
    $line = collect($r['baris'])->firstWhere('user_id', $uid);
    expect($line['hari']['2026-09-04']['status'])->toBe('ALFA');
    $kantor = app(HrisDivisiService::class)->create(['nama' => 'Kantor Rekap Uji', 'jenis' => 'kantor'], 'test');
    app(HrisKaryawanService::class)->update($uid, ['divisi_id' => $kantor->id], 'test');
    $r = app(HrisRekapAbsensiService::class)->rekap('2026-09');
    expect(collect($r['baris'])->firstWhere('user_id', $uid)['hari']['2026-09-04']['status'])->toBe('LIBUR');
});

it('lets approved CUTI override ALFA', function () {
    rekapHr();
    $uid = hrisBarCrew();
    expect($uid)->not->toBeNull();
    hrisClearMonth($uid, '2026-09');
    hrisPlantShift($uid, '2026-09-05', 'PAGI', '08:00', '17:00');
    HrisPengajuan::query()->create(['user_id' => $uid, 'jenis' => 'CUTI', 'tgl_mulai' => '2026-09-05', 'tgl_selesai' => '2026-09-05', 'hari' => 1, 'alasan' => 'Uji', 'status' => 'DISETUJUI']);
    $line = collect(app(HrisRekapAbsensiService::class)->rekap('2026-09')['baris'])->firstWhere('user_id', $uid);
    expect($line['hari']['2026-09-05']['status'])->toBe('CUTI');
});

it('counts one SPLIT day and marks it incomplete when a block punch is missing', function () {
    rekapHr();
    $uid = hrisBarCrew();
    expect($uid)->not->toBeNull();
    app(HrisShiftService::class)->update('SPLIT', ['blok' => [
        ['mulai' => '10:00', 'selesai' => '14:00'], ['mulai' => '18:00', 'selesai' => '22:00'],
    ]], 'test');
    hrisClearMonth($uid, '2026-09');
    hrisPlantShift($uid, '2026-09-06', 'SPLIT', '10:00', '22:00');
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => '2026-09-06', 'arah' => 'MASUK', 'blok' => 1, 'status' => 'VALID', 'waktu' => hrisMs(2026, 9, 6, 10, 0), 'shift_mulai' => '10:00']);
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => '2026-09-06', 'arah' => 'PULANG', 'blok' => 1, 'status' => 'VALID', 'waktu' => hrisMs(2026, 9, 6, 14, 0), 'shift_mulai' => '10:00']);
    $line = collect(app(HrisRekapAbsensiService::class)->rekap('2026-09')['baris'])->firstWhere('user_id', $uid);
    expect($line['hari']['2026-09-06']['status'])->toBe('TIDAK_LENGKAP')->and($line['total']['tidak_lengkap'])->toBe(1)->and($line['total']['hadir'])->toBe(1);
});

it('allows a head to read a recap in their scope', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-09', ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertOk();
});

it('refuses recap access for crew without scope', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    test()->getJson('/api/v1/hris/kelola/rekap?bulan=2026-09', ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])->assertForbidden();
});

it('reports approved requests whose roster cells are missing', function () {
    $uid = hrisBarCrew();
    expect($uid)->not->toBeNull();
    $req = HrisPengajuan::query()->create(['user_id' => $uid, 'jenis' => 'CUTI',
        'tgl_mulai' => '2026-11-02', 'tgl_selesai' => '2026-11-03', 'hari' => 2,
        'alasan' => 'Uji', 'status' => 'DISETUJUI']);
    $this->mock(JadwalService::class, function ($m): void {
        $m->shouldReceive('shiftRange')->andReturn(['rows' => []]);
    });

    $out = app(HrisHarianService::class)->rekonsiliasiJadwal('2026-11-03');

    expect($out['diperiksa'])->toBe(1);
    expect($out['hilang'])->toBe([$uid.'|2026-11-02|'.$req->id, $uid.'|2026-11-03|'.$req->id]);
});
