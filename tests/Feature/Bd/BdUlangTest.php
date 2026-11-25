<?php

require_once __DIR__.'/helpers.php';

use App\Modules\Bd\Services\BdUlang;

it('finds the next monthly and yearly occurrence', function () {
    expect(BdUlang::langkah('2026-11-25', 'bulanan_akhir'))->toBe('2026-12-30')
        ->and(BdUlang::langkah('2026-01-31', 'bulanan'))->toBe('2026-02-28')
        ->and(BdUlang::langkah('2024-02-29', 'tahunan'))->toBe('2025-02-28');
});

/* Vertical slice BD: reviewers + pindahKe ride in the row JSON (state/saveAll/addPo compat);
   t.ulang k/... keeps old presets unchanged, ended series birth nothing. */

it('round-trips reviewers and pindahKe through the v1 surface', function () {
    $token = loginAs(officeUser('u-novi'));
    $res = $this->withToken($token)->postJson('/api/v1/bd/tasks', [
        'name' => 'Review slice', 'pics' => ['p9'], 'deadline' => '2026-12-01',
        'status' => 'Review', 'reviewers' => ['p9'], 'pindahKe' => ['st' => 'Doing', 'at' => 123],
    ])->assertCreated();
    $id = $res->json('data.id');
    $v = $res->json('meta.version');
    expect($res->json('data.reviewers'))->toBe(['p9'])->and($res->json('data.pindahKe'))->toBe(['st' => 'Doing', 'at' => 123]);

    // state + saveAll compat carry both fields
    $state = $this->withToken($token)->getJson('/api/v1/bd/state')->assertOk()->json('data.tasks');
    $row = collect($state)->firstWhere('id', $id);
    expect($row['reviewers'])->toBe(['p9'])->and($row['pindahKe'])->toBe(['st' => 'Doing', 'at' => 123]);

    $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id?version=$v", ['status' => 'Doing'])
        ->assertOk()->assertJsonPath('data.status', 'Doing');
    $this->withToken($token)->deleteJson("/api/v1/bd/tasks/$id?version=".
        $this->withToken($token)->getJson("/api/v1/bd/tasks/$id")->json('meta.version'))->assertOk();
});

it('labels legacy and custom recurrence like the agent surface', function () {
    expect(BdUlang::label('harian'))->toBe('Setiap hari');
    expect(BdUlang::label('kerja'))->toBe('Hari kerja (Sen-Jum)');
    expect(BdUlang::label('mingguan', '2026-10-27'))->toBe('Setiap minggu hari Selasa');
    expect(BdUlang::label('bulanan', '2026-10-15'))->toBe('Setiap bulan tanggal 15');
    expect(BdUlang::label('bulanan_ke', '2026-10-27'))->toBe('Setiap bulan, Selasa ke-4');
    expect(BdUlang::label('bulanan_akhir', '2026-10-27'))->toBe('Setiap bulan, Selasa terakhir');
    expect(BdUlang::label('tahunan', '2026-10-27'))->toBe('Setiap tahun');
    expect(BdUlang::label('k/2/minggu/1,3//', '2026-10-27'))->toBe('Setiap 2 minggu: Senin, Rabu');
    expect(BdUlang::label('k/1/minggu///x:3', '2026-10-27'))->toBe('Setiap minggu hari Selasa, 3x saja');
    expect(BdUlang::label('k/1/bulan//tgl/d:2026-12-31', '2026-10-15'))->toContain('sampai');
    expect(BdUlang::label('asal-tidak-dikenal'))->toBe('');
    expect(BdUlang::label('k/0/minggu///'))->toBe('');
});

it('ends custom series and steps monthly weekdays like the old client', function () {
    // x: quota counts chain length + missed dates
    expect(BdUlang::seriBerakhir(['ulang' => 'k/1/minggu///x:2'], '2026-11-03', 2, 0))->toBeTrue();
    expect(BdUlang::seriBerakhir(['ulang' => 'k/1/minggu///x:3'], '2026-11-03', 1, 1))->toBeFalse();
    expect(BdUlang::seriBerakhir(['ulang' => 'k/1/minggu///x:3'], '2026-11-03', 2, 1))->toBeTrue();
    // d: past the end date
    expect(BdUlang::seriBerakhir(['ulang' => 'k/1/minggu///d:2026-11-01'], '2026-11-03', 0, 0))->toBeTrue();
    expect(BdUlang::seriBerakhir(['ulang' => 'k/1/minggu///d:2026-11-01'], '2026-10-27', 0, 0))->toBeFalse();
    // old presets never end
    expect(BdUlang::seriBerakhir(['ulang' => 'mingguan'], '2027-01-01', 99, 99))->toBeFalse();
    // next occurrence skips ahead, monthly ke- skips months without it
    expect(BdUlang::deadlineBerikut(['ulang' => 'harian', 'deadline' => '2026-01-01'], '2026-10-29'))->toBe('2026-10-29');
    expect(BdUlang::sah(''))->toBeFalse();
});
