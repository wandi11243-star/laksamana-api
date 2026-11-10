<?php

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Hris\Models\HrisRosterStatus;
use App\Modules\Hris\Services\HrisDivisiService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisRosterService;
use App\Modules\Hris\Services\HrisSettingsService;

require_once __DIR__.'/helpers.php';

function rosterKelengkapanHeaders(string $uid): array
{
    return ['Authorization' => 'Bearer '.hrisToken($uid)];
}

it('validates roster opening day settings', function () {
    expect(app(HrisSettingsService::class)->save(['rosterHariMulai' => 24])['rosterHariMulai'])->toBe(24);
    expect(fn () => app(HrisSettingsService::class)->save(['rosterHariMulai' => 29]))->toThrow(HrisError::class);
});

it('returns summary to HR and counts OFF as filled', function () {
    hrisMakeHr('u-admin');
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $div = HrisDivisi::query()->where('kode', 'bar')->firstOrFail();
    app(HrisRosterService::class)->simpan(null, [['u' => 'u-yuzaalfarel', 'd' => '2026-11-01', 't' => 'OFF']], [], 'HR');
    $hr = test()->getJson('/api/v1/hris/kelola/roster/ringkasan?bulan=2026-11', rosterKelengkapanHeaders('u-admin'))->assertOk()->json('data');
    $bar = collect($hr['divisi'])->firstWhere('kode', 'bar');
    expect($bar['sel_terisi'])->toBeGreaterThanOrEqual(1)->and($bar['sel_wajib'])->toBeGreaterThan(0);
});

it('limits the summary to the head division', function () {
    app(HrisDivisiService::class)->list(false);
    $head = test()->getJson('/api/v1/hris/kelola/roster/ringkasan?bulan=2026-11', rosterKelengkapanHeaders('u-arif'))
        ->assertOk()->json('data.divisi');
    expect($head)->toHaveCount(1)->and($head[0]['kode'])->toBe('bar');
});

it('refuses crew from the roster summary', function () {
    test()->getJson('/api/v1/hris/kelola/roster/ringkasan?bulan=2026-11', rosterKelengkapanHeaders('u-yuzaalfarel'))->assertForbidden();
});

it('marks complete, clears on a changing save but preserves it on a no-op save', function () {
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $div = HrisDivisi::query()->where('kode', 'bar')->firstOrFail();
    // A head may only edit future dates and the clock is real, so use next month.
    $bulan = date('Y-m', strtotime('first day of next month'));
    $tgl = $bulan.'-03';
    app(HrisRosterService::class)->simpan(null, [['u' => 'u-yuzaalfarel', 'd' => $tgl, 't' => 'OFF']], [], 'HR');
    $headers = rosterKelengkapanHeaders('u-arif');
    $marked = test()->postJson('/api/v1/hris/kelola/roster/selesai', ['bulan' => $bulan, 'divisi_id' => $div->id,
        'selesai' => true], $headers)->assertOk()->json('data');
    expect($marked['selesai'])->not->toBeNull();
    app(HrisRosterService::class)->simpan(['bar'], [['u' => 'u-yuzaalfarel', 'd' => $tgl, 't' => 'PAGI']], [], 'Arif', 'u-arif');
    expect(HrisRosterStatus::query()->where('bulan', $bulan)->where('divisi_id', $div->id)->value('selesai_at'))->toBeNull();

    test()->postJson('/api/v1/hris/kelola/roster/selesai', ['bulan' => $bulan, 'divisi_id' => $div->id,
        'selesai' => true], $headers)->assertOk();
    app(HrisRosterService::class)->simpan(['bar'], [['u' => 'u-yuzaalfarel', 'd' => $tgl, 't' => 'PAGI']], [], 'Arif', 'u-arif');
    expect(HrisRosterStatus::query()->where('bulan', $bulan)->where('divisi_id', $div->id)->value('selesai_at'))->not->toBeNull();
});

it('refuses completion changes inside a locked period', function () {
    app(HrisDivisiService::class)->list(false);
    $div = HrisDivisi::query()->where('kode', 'bar')->firstOrFail();
    HrisPeriode::query()->create(['bulan' => '2026-11', 'status' => 'TERKUNCI']);
    test()->postJson('/api/v1/hris/kelola/roster/selesai', ['bulan' => '2026-11', 'divisi_id' => $div->id,
        'selesai' => true], rosterKelengkapanHeaders('u-arif'))
        ->assertStatus(409)->assertJsonPath('error.code', 'periode_terkunci');
});

it('creates one monthly roster announcement and catches up before deadline only', function () {
    $svc = app(HrisHarianService::class);
    expect($svc->umumkanRoster('2026-10-20')['dibuat'])->toBeTrue();
    expect($svc->umumkanRoster('2026-10-21')['dibuat'])->toBeFalse();
    expect($svc->umumkanRoster('2026-11-01')['dibuat'])->toBeFalse();
    expect($svc->umumkanRoster('2026-11-20')['dibuat'])->toBeTrue();
});
