<?php

use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisPengingatAbsen;
use App\Modules\Hris\Services\HrisPush;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;

uses(LaravelTestCase::class);

/*
 * HRIS push wording and shift timing, without a database. The sending paths
 * are in tests/Feature/Hris/PushHrisTest.php.
 */

it('words a rejected leave request with the note', function () {
    $m = new HrisPengajuan(['user_id' => 'u-a', 'jenis' => 'CUTI', 'status' => 'DITOLAK',
        'tgl_mulai' => '2026-12-12', 'tgl_selesai' => '2026-12-14', 'hrd_nota' => 'Event akhir tahun']);
    $m->id = 'p1';

    [$ke, $judul, $isi, $url] = HrisPush::pesanPutusan($m);

    expect($ke)->toBe(['u-a'])->and($judul)->toBe('Cuti ditolak')
        ->and($isi)->toBe('12–14 Des · Event akhir tahun')->and($url)->toBe('/pengajuan/saya');

    $m->status = HrisPengajuan::MENUNGGU_HRD;
    expect(HrisPush::pesanPutusan($m))->toBeNull();
});

it('formats single days and ranges across months', function () {
    expect(HrisPush::rentang('2026-12-12', '2026-12-12'))->toBe('12 Des')
        ->and(HrisPush::rentang('2026-12-30', '2027-01-02'))->toBe('30 Des – 2 Jan')
        ->and(HrisPush::tgl('bukan tanggal'))->toBe('');
});

it('puts a night shift end on the next day', function () {
    [$mulai, $selesai] = HrisPengingatAbsen::rentangMs('2026-12-10', '22:00', '06:00');

    expect($selesai - $mulai)->toBe(8 * 3600000)
        ->and(HrisPengingatAbsen::rentangMs('2026-12-10', '', '06:00'))->toBe([null, null]);
});
