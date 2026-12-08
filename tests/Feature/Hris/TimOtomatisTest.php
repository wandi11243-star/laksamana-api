<?php

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisJabatanService;
use App\Modules\Hris\Services\HrisJadwalSinkron;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisMasterBawaan;
use App\Modules\Hris\Services\HrisTimOtomatisService;

/*
 * Tim from Divisi + Jabatan, end to end through the services: labels,
 * preview, apply (losses need a confirmation), and the Tim moving along with
 * a Divisi change only when it already followed the proposal. Creates its own
 * Karyawan (random names), so it needs no particular restored rows; every
 * test runs inside a transaction (Tests\TestCase).
 */

function timUjiSiapkan(): array
{
    app(HrisMasterBawaan::class)->pastikan();
    $acak = substr(md5((string) microtime(true)), 0, 6);
    $kantor = HrisDivisi::query()->create(['kode' => 'kantor-uji-'.$acak, 'nama' => 'Kantor Uji '.$acak,
        'jenis' => 'kantor', 'urutan' => 999, 'aktif' => true]);
    $level = (string) HrisJabatanLevel::query()->orderBy('urutan')->value('id');
    $jabatan = app(HrisJabatanService::class);
    $direktur = $jabatan->create(['nama' => 'Direktur Uji '.$acak, 'level_id' => $level], 'Uji');
    $barista = $jabatan->create(['nama' => 'Barista Uji '.$acak, 'level_id' => $level], 'Uji');
    $bar = HrisDivisi::query()->where('kode', 'bar')->firstOrFail();
    $kitchen = HrisDivisi::query()->where('kode', 'kitchen')->firstOrFail();
    $kar = app(HrisKaryawanService::class);
    $a = $kar->create(['nama' => 'Uji Tim A '.$acak, 'pin' => '4821', 'tim' => 'Office, CEO',
        'divisi_id' => $kantor->id, 'jabatan_id' => $direktur->id, 'status_kerja' => 'TETAP', 'tanggal_gabung' => '2026-01-01'], 'Uji');
    $b = $kar->create(['nama' => 'Uji Tim B '.$acak, 'pin' => '4822', 'tim' => 'Bar',
        'divisi_id' => $bar->id, 'jabatan_id' => $barista->id, 'status_kerja' => 'TETAP', 'tanggal_gabung' => '2026-01-01'], 'Uji');
    $c = $kar->create(['nama' => 'Uji Tim C '.$acak, 'pin' => '4823', 'tim' => 'Bar Spesial',
        'divisi_id' => $bar->id, 'jabatan_id' => $barista->id, 'status_kerja' => 'TETAP', 'tanggal_gabung' => '2026-01-01'], 'Uji');

    return ['direktur' => (string) $direktur->id, 'barista' => (string) $barista->id, 'kitchen' => (string) $kitchen->id,
        'a' => $a['user_id'], 'b' => $b['user_id'], 'c' => $c['user_id']];
}

function timUjiBaris(string $uid): array
{
    foreach (app(HrisTimOtomatisService::class)->pratinjau() as $row) {
        if ($row['user_id'] === $uid) {
            return $row;
        }
    }
    throw new RuntimeException("$uid not in preview");
}

function timUjiUser(string $uid): array
{
    $access = app(OfficeAccess::class);
    $access->forgetUser($uid);

    return $access->userById($uid) ?? [];
}

it('saves labels per Jabatan and proposes Divisi + labels', function () {
    $x = timUjiSiapkan();
    $tim = app(HrisTimOtomatisService::class);
    $tim->simpanLabel([$x['direktur'] => ' CEO ', $x['barista'] => ''], 'Uji');

    expect($tim->label()[$x['direktur']])->toBe('CEO')
        ->and(timUjiBaris($x['a']))->toMatchArray(['tim_usulan' => 'Office, CEO', 'sama' => true, 'dampak' => null])
        ->and(timUjiBaris($x['b']))->toMatchArray(['tim_usulan' => 'Bar', 'sama' => true]);
});

it('refuses a label for an unknown Jabatan', function () {
    timUjiSiapkan();
    app(HrisTimOtomatisService::class)->simpanLabel(['01xxxxxxxxxxxxxxxxxxxxxxxx' => 'CEO'], 'Uji');
})->throws(HrisError::class, 'Jabatan tidak dikenal.');

it('applies a Tim without touching PIN, active or phone', function () {
    $x = timUjiSiapkan();
    $tim = app(HrisTimOtomatisService::class);
    $tim->simpanLabel([$x['barista'] => 'Head'], 'Uji');
    $sebelum = timUjiUser($x['b']);

    $hasil = $tim->terapkan([$x['b']], [], 'Uji');
    $sesudah = timUjiUser($x['b']);

    expect($hasil[0]['status'])->toBe('diterapkan')
        ->and($sesudah['keterangan'])->toBe('Bar, Head')
        ->and($sesudah['pin'])->toBe($sebelum['pin'])
        ->and((int) $sesudah['active'])->toBe(1)
        ->and((string) ($sesudah['no_hp'] ?? ''))->toBe((string) ($sebelum['no_hp'] ?? ''))
        ->and($tim->terapkan([$x['b']], [], 'Uji')[0]['status'])->toBe('sama');
});

it('skips a change that takes access away until HR confirms it', function () {
    $x = timUjiSiapkan();
    $tim = app(HrisTimOtomatisService::class);
    // No CEO label: the proposal "Office" drops Jadwal + DW access of "Office, CEO".
    $baris = timUjiBaris($x['a']);
    expect($baris['tim_usulan'])->toBe('Office')
        ->and($baris['dampak']['akses_hilang'])->toBe(['Modul Jadwal', 'Modul DW'])
        ->and($baris['dampak']['ada_yang_hilang'])->toBeTrue();

    expect($tim->terapkan([$x['a']], [], 'Uji')[0]['status'])->toBe('dilewati')
        ->and(timUjiUser($x['a'])['keterangan'])->toBe('Office, CEO');

    expect($tim->terapkan([$x['a']], [$x['a']], 'Uji')[0]['status'])->toBe('diterapkan')
        ->and(timUjiUser($x['a'])['keterangan'])->toBe('Office');
});

it('moves an applied Tim along with a Divisi change, and leaves a hand-made Tim alone', function () {
    $x = timUjiSiapkan();
    $tim = app(HrisTimOtomatisService::class);
    $tim->simpanLabel([$x['barista'] => 'Head'], 'Uji');
    $tim->terapkan([$x['b']], [], 'Uji');
    $kar = app(HrisKaryawanService::class);

    $b = $kar->update($x['b'], ['divisi_id' => $x['kitchen']], 'Uji');
    $c = $kar->update($x['c'], ['divisi_id' => $x['kitchen']], 'Uji');

    expect($b['tim_berubah'])->toBe(['dari' => 'Bar, Head', 'ke' => 'Kitchen, Head'])
        ->and($b['peringatan'])->toBe([])
        ->and(timUjiUser($x['b'])['keterangan'])->toBe('Kitchen, Head')
        ->and(app(HrisJadwalSinkron::class)->divOverride()[$x['b']] ?? null)->toBe('kitchen')
        ->and($c)->not->toHaveKey('tim_berubah')
        ->and(timUjiUser($x['c'])['keterangan'])->toBe('Bar Spesial');
});

it('keeps a Tim untouched when only other fields change', function () {
    $x = timUjiSiapkan();
    $r = app(HrisKaryawanService::class)->update($x['a'], ['status_kerja' => 'KONTRAK'], 'Uji');

    expect($r)->not->toHaveKey('tim_berubah')
        ->and(timUjiUser($x['a'])['keterangan'])->toBe('Office, CEO');
});
