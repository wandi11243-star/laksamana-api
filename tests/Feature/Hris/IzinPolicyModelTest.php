<?php

use App\Modules\Hris\Models\HrisIzinPolicy;

require_once __DIR__.'/helpers.php';

/*
 * Leave policy models (B ramping): the most specific aktif policy wins,
 * steps stay ordered, and inactive rows never match.
 */

function hrisPolicy(array $over = [], array $tahapan = []): HrisIzinPolicy
{
    $p = HrisIzinPolicy::query()->create([
        'divisi_id' => $over['divisi_id'] ?? null,
        'jenis' => $over['jenis'] ?? 'CUTI',
        'nama' => $over['nama'] ?? 'Uji',
        'aktif' => $over['aktif'] ?? true,
        'prioritas' => $over['prioritas'] ?? 0,
    ]);
    $no = 0;
    foreach ($tahapan as $t) {
        $no++;
        $p->tahapan()->create([
            'urutan' => $no, 'peran' => $t[0],
            'aturan' => $t[1] ?? 'SATU_CUKUP',
            'min_hari' => $t[2] ?? null,
        ]);
    }

    return $p->fresh();
}

it('prefers the division policy over the default', function () {
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default'],
        [['KEPALA_DIVISI'], ['HR']]);
    hrisPolicy(['divisi_id' => 'div-A', 'jenis' => 'CUTI', 'nama' => 'Div A'],
        [['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);

    $policy = HrisIzinPolicy::aktifUntuk('div-A', 'CUTI');

    expect($policy?->divisi_id)->toBe('div-A');
    expect(HrisIzinPolicy::aktifUntuk('div-B', 'CUTI')?->divisi_id)->toBeNull();
});

it('ignores inactive policies', function () {
    hrisPolicy(['divisi_id' => 'div-A', 'jenis' => 'CUTI', 'aktif' => false], [['HR']]);
    hrisPolicy(['jenis' => 'CUTI'], [['HR']]);

    expect(HrisIzinPolicy::aktifUntuk('div-A', 'CUTI')?->divisi_id)->toBeNull();
});

it('keeps the steps ordered', function () {
    $p = hrisPolicy(['divisi_id' => 'div-A', 'jenis' => 'CUTI'],
        [['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);

    expect($p->tahapan()->pluck('peran')->all())->toBe(['HR', 'FINANCE']);
    expect($p->tahapan()->where('peran', 'FINANCE')->first()->min_hari)->toBe(4);
});
