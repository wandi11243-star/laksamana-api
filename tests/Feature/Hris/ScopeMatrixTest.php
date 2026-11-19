<?php

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisRosterStatus;
use App\Modules\Hris\Services\HrisDivisiService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Hris\Services\HrisRosterKelengkapanService;
use App\Modules\Hris\Services\HrisRosterService;
use App\Modules\Jadwal\Services\JadwalService;

require_once __DIR__.'/helpers.php';

/*
 * Matriks lingkup + pengingat roster (plan 020, test-only): pin batas
 * otorisasi divisi (sendiri/divisi/semua) dan tenggat pengingat roster
 * bulan depan. Satu identitas HTTP per test; sisi lain lewat service.
 * Produksi tidak disentuh: semua pin membaca perilaku yang ada.
 */

/** Divisi HRIS6900 oleh kode. */
function matriksDivisi(string $kode): HrisDivisi
{
    return HrisDivisi::query()->where('kode', $kode)->firstOrFail();
}

/** Pengajuan IZIN (tanpa saldo) untuk antrean kepala. */
function matriksIzin(string $uid, string $dari = '2026-11-02'): HrisPengajuan
{
    hrisSettings();
    $id = hrisIzinJenisId('Izin Biasa');
    HrisIzinJenis::query()->whereKey($id)->update(['tanpa_kepala' => false]);

    return app(HrisRequestService::class)->create(hrisMe($uid),
        ['jenis' => 'IZIN', 'izin_jenis_id' => $id, 'dari' => $dari, 'alasan' => 'Uji matriks',
            'lampiran' => hrisFoto(), 'lampiran_nama' => 'surat.jpg']);
}

/** u-arif menjadi kepala dua divisi (bar bawaan dump + kitchen). */
function matriksDuaKepala(): void
{
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $dapati = app(HrisDivisiService::class)->kepala(matriksDivisi('kitchen'));
    app(HrisDivisiService::class)->setKepala(matriksDivisi('kitchen')->id,
        array_values(array_unique([...$dapati, 'u-arif'])), 'test');
}

/** Anggota bar kedua selain u-arif (untuk pola dua kru). */
function matriksDuaKruBar(): array
{
    $ids = [];
    foreach (app(JadwalService::class)->rosterWithDivisi() as $x) {
        $x = (array) $x;
        if (($x['divisi'] ?? '') === 'bar' && ($x['id'] ?? '') !== '' && $x['id'] !== 'u-arif') {
            $ids[] = (string) $x['id'];
        }
    }
    sort($ids);

    return $ids;
}

/** Nama tampil roster untuk pesan peringatan. */
function matriksNama(string $uid): string
{
    foreach (app(JadwalService::class)->rosterWithDivisi() as $x) {
        $x = (array) $x;
        if ((string) ($x['id'] ?? '') === $uid) {
            return (string) ($x['name'] ?? $uid);
        }
    }

    return $uid;
}

it('memetakan peran ke lingkup: kru sendiri, kepala divisi, HR semua', function (string $uid, bool $jadikanHr, string $lingkup) {
    if ($jadikanHr) {
        hrisMakeHr($uid);
    }
    expect(app(HrisLingkup::class)->lingkup(hrisMe($uid)))->toBe($lingkup);
})->with([
    'kru bar' => ['u-yuzaalfarel', false, 'sendiri'],
    'nonshift' => ['u-andry', false, 'sendiri'],
    'kepala bar' => ['u-arif', false, 'divisi'],
    'HR' => ['u-admin', true, 'semua'],
]);

it('kru hanya melihat diri sendiri walau meminta orang lain', function () {
    $lingkup = app(HrisLingkup::class);
    expect($lingkup->scopeUsers(hrisMe('u-yuzaalfarel'), null))->toBe(['u-yuzaalfarel'])
        ->and($lingkup->scopeUsers(hrisMe('u-yuzaalfarel'), 'u-arif'))->toBe(['u-yuzaalfarel'])
        ->and(fn () => $lingkup->assertCanSee(hrisMe('u-yuzaalfarel'), 'u-arif'))
        ->toThrow(HrisError::class, 'Tidak berhak melihat data ini.');
});

it('kepala hanya melihat divisinya dan menolak divisi lain', function () {
    $lingkup = app(HrisLingkup::class);
    $boleh = $lingkup->scopeUsers(hrisMe('u-arif'), null);
    expect($boleh)->toContain('u-arif', 'u-yuzaalfarel')
        ->and($boleh)->not->toContain('u-adit', 'u-andry', 'u-admin');

    $milikDapur = 'u-mputraariza';
    expect(fn () => $lingkup->scopeUsers(hrisMe('u-arif'), $milikDapur))
        ->toThrow(HrisError::class, 'Hanya HR dan Kepala Divisi');
});

it('HR melihat semua: tanpa filter utuh, dengan filter satu id asing', function () {
    hrisMakeHr('u-admin');
    $lingkup = app(HrisLingkup::class);
    expect($lingkup->scopeUsers(hrisMe('u-admin'), null))->toBeNull()
        ->and($lingkup->scopeUsers(hrisMe('u-admin'), 'siapa-saja-bahkan-asing'))->toBe(['siapa-saja-bahkan-asing']);
});

it('kepala dua divisi melihat kedua divisinya, bukan divisi ketiga', function () {
    matriksDuaKepala();
    $lingkup = app(HrisLingkup::class);
    $kepala = $lingkup->headDivisi(hrisMe('u-arif'));
    sort($kepala);
    expect($kepala)->toBe(['bar', 'kitchen']);

    $boleh = $lingkup->scopeUsers(hrisMe('u-arif'), null);
    expect($boleh)->toContain('u-arif', 'u-yuzaalfarel', 'u-mputraariza')
        ->and($boleh)->not->toContain('u-ayunita', 'u-andry');

    // Minta anggota divisi kedua sekarang boleh.
    expect($lingkup->scopeUsers(hrisMe('u-arif'), 'u-mputraariza'))->toBe(['u-mputraariza']);
    expect(fn () => $lingkup->scopeUsers(hrisMe('u-arif'), 'u-ayunita'))
        ->toThrow(HrisError::class, 'Hanya HR dan Kepala Divisi');
});

it('roster mati: kepala kembali ke diri sendiri, daftar pengguna kosong', function () {
    app(HrisDivisiService::class)->list(false);
    hrisMakeHr('u-admin');
    $this->mock(JadwalService::class, function ($m): void {
        $m->makePartial();
        $m->shouldReceive('rosterWithDivisi')->andThrow(new RuntimeException('roster mati'));
    });

    $lingkup = app(HrisLingkup::class);
    expect($lingkup->scopeUsers(hrisMe('u-arif'), null))->toBe(['u-arif'])
        ->and($lingkup->scopeUsers(hrisMe('u-admin'), null))->toBeNull()
        ->and($lingkup->daftarPengguna(hrisMe('u-arif')))->toBe([])
        ->and($lingkup->daftarPengguna(hrisMe('u-admin')))->toBe([])
        // Roster mati: orang lain tetap ditolak, lewat galat scopeUsers.
        ->and(fn () => $lingkup->assertCanSee(hrisMe('u-arif'), 'u-yuzaalfarel'))
        ->toThrow(HrisError::class, 'Hanya HR dan Kepala Divisi');
});

it('keputusan: kepala atas divisinya, bukan diri sendiri atau divisi lain', function () {
    hrisMakeHr('u-admin');
    $lingkup = app(HrisLingkup::class);
    $lingkup->assertMayDecide(hrisMe('u-arif'), 'u-yuzaalfarel');
    $lingkup->assertMayDecide(hrisMe('u-admin'), 'u-yuzaalfarel');
    $lingkup->assertMayDecide(hrisMe('u-admin'), 'u-admin');

    expect(fn () => $lingkup->assertMayDecide(hrisMe('u-arif'), 'u-arif'))
        ->toThrow(HrisError::class, 'sendiri')
        ->and(fn () => $lingkup->assertMayDecide(hrisMe('u-arif'), 'u-mputraariza'))
        ->toThrow(HrisError::class, 'bersangkutan')
        ->and(fn () => $lingkup->assertMayDecide(hrisMe('u-yuzaalfarel'), 'u-arif'))
        ->toThrow(HrisError::class, 'bersangkutan');
});

it('antrean kepala: hanya pengajuan divisinya, tanpa pengajuan sendiri', function () {
    $kru = matriksDuaKruBar()[0];
    $milikKru = matriksIzin($kru)->id;
    $milikSendiri = matriksIzin('u-arif')->id;
    $milikDapur = matriksIzin('u-mputraariza')->id;

    $ids = array_column(app(HrisRequestService::class)->antreanKepala(hrisMe('u-arif')), 'id');
    expect($ids)->toContain($milikKru)
        ->and($ids)->not->toContain($milikSendiri, $milikDapur);
});

it('kepala dua divisi melihat antrean dua divisi, bukan divisi ketiga', function () {
    matriksDuaKepala();
    $kruBar = matriksDuaKruBar()[0];
    $idBar = matriksIzin($kruBar)->id;
    $idDapur = matriksIzin('u-mputraariza', '2026-11-03')->id;
    $idFloor = matriksIzin('u-ayunita', '2026-11-04')->id;

    $ids = array_column(app(HrisRequestService::class)->antreanKepala(hrisMe('u-arif')), 'id');
    expect($ids)->toContain($idBar, $idDapur)->and($ids)->not->toContain($idFloor);
});

it('divisi tanpa kepala dan nonshift tak terlihat kepala mana pun, diambil HR', function () {
    hrisMakeHr('u-admin');
    $idCleaning = matriksIzin('u-rianpakpahan')->id; // cleaning tanpa kepala
    $idNonshift = matriksIzin('u-andry', '2026-11-03')->id;

    foreach (['u-arif', 'u-adit', 'u-safriandi', 'u-mella'] as $kepala) {
        $ids = array_column(app(HrisRequestService::class)->antreanKepala(hrisMe($kepala)), 'id');
        expect($ids)->not->toContain($idCleaning, $idNonshift);
    }

    // Kepala yang salah ditolak; HR mengambil langkah kepala.
    expect(fn () => app(HrisRequestService::class)->decide(hrisMe('u-arif'),
        HrisPengajuan::query()->findOrFail($idCleaning), 'DISETUJUI', 'ok'))
        ->toThrow(HrisError::class, 'Kepala Divisi yang bersangkutan');
    $lolos = app(HrisRequestService::class)->decide(hrisMe('u-admin'),
        HrisPengajuan::query()->findOrFail($idCleaning), 'DISETUJUI', 'ok');
    expect($lolos->status)->toBe('MENUNGGU_HRD');
});

it('kru dan HR tak punya antrean kepala', function () {
    hrisMakeHr('u-admin');
    matriksIzin(matriksDuaKruBar()[0]);
    expect(app(HrisRequestService::class)->antreanKepala(hrisMe('u-yuzaalfarel')))->toBe([])
        ->and(app(HrisRequestService::class)->antreanKepala(hrisMe('u-admin')))->toBe([]);
});

it('antrean kepala tampil di tim/persetujuan untuk kepala', function () {
    $milikKru = matriksIzin(matriksDuaKruBar()[0])->id;

    $kepala = test()->getJson('/api/v1/hris/tim/persetujuan',
        ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertOk()->json('data');
    expect(array_column($kepala['pengajuan'], 'id'))->toContain($milikKru);
});

it('antrean kepala kosong untuk kru lewat HTTP', function () {
    matriksIzin(matriksDuaKruBar()[0]);

    $kru = test()->getJson('/api/v1/hris/tim/persetujuan',
        ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])->assertOk()->json('data');
    expect($kru['pengajuan'])->toBe([]);
});

it('HR melihat semua anggota roster berdamping nama dan divisi', function () {
    hrisMakeHr('u-admin');
    $roster = app(JadwalService::class)->rosterWithDivisi();
    $daftar = app(HrisLingkup::class)->daftarPengguna(hrisMe('u-admin'));

    expect($daftar)->toHaveCount(count($roster));
    foreach ($daftar as $row) {
        expect($row)->toHaveKeys(['id', 'nama', 'divisi']);
    }
    $urut = $daftar;
    usort($urut, fn ($a, $b) => strcmp((string) $a['nama'], (string) $b['nama']) ?: strcmp((string) $a['id'], (string) $b['id']));
    expect($daftar)->toBe($urut);
});

it('kepala hanya melihat divisinya lewat daftar pengguna', function () {
    $lingkup = app(HrisLingkup::class);
    $daftar = $lingkup->daftarPengguna(hrisMe('u-arif'));
    $boleh = $lingkup->scopeUsers(hrisMe('u-arif'), null);

    $ids = array_column($daftar, 'id');
    sort($ids);
    $urut = $boleh;
    sort($urut);
    expect($ids)->toBe($urut);
    foreach ($daftar as $row) {
        expect($row['divisi'])->toBe('bar');
    }
});

it('kru ditolak dari daftar pengguna lewat service dan HTTP', function () {
    expect(fn () => app(HrisLingkup::class)->daftarPengguna(hrisMe('u-yuzaalfarel')))
        ->toThrow(HrisError::class, 'Daftar pengguna hanya untuk HR dan Kepala Divisi');
    test()->getJson('/api/v1/hris/pengguna',
        ['Authorization' => 'Bearer '.hrisToken('u-yuzaalfarel')])->assertForbidden();
});

it('kepala melihat daftar pengguna divisinya lewat HTTP', function () {
    $r = test()->getJson('/api/v1/hris/pengguna',
        ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertOk()->json('data.pengguna');
    expect($r)->not->toBe([]);
    foreach ($r as $row) {
        expect($row['divisi'])->toBe('bar');
    }
});

it('pengingat roster tampil sebagai info sejak hari mulai sampai tenggat', function () {
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $ringkas = app(HrisRosterKelengkapanService::class)->ringkasan('2026-11', ['bar']);
    $bar = $ringkas['divisi'][0];
    $pagi = hrisMs((int) substr($ringkas['mulai'], 0, 4), (int) substr($ringkas['mulai'], 5, 2), (int) substr($ringkas['mulai'], 8, 2), 9, 0);

    $semua = app(HrisPerhatianService::class)->untuk(hrisMe('u-arif'), $pagi);
    $item = collect($semua)->firstWhere('kode', 'roster_bulan_depan');
    expect($item)->not->toBeNull()
        ->and($item['judul'])->toContain('November')
        ->and($item['pesan'])->toBe("{$bar['persen']}% terisi, {$bar['sel_kosong']} sel kosong. Tenggat {$ringkas['tenggat']}.")
        ->and($item['tingkat'])->toBe('info')
        ->and($item['layar'])->toBe('/kelola/roster?bulan=2026-11&divisi=bar');
});

it('pengingat roster menjadi penting dengan kata lewat tenggat', function () {
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $ringkas = app(HrisRosterKelengkapanService::class)->ringkasan('2026-11', ['bar']);
    $bar = $ringkas['divisi'][0];
    $esok = date('Y-m-d', strtotime($ringkas['tenggat'].' +1 day'));
    $telat = hrisMs((int) substr($esok, 0, 4), (int) substr($esok, 5, 2), (int) substr($esok, 8, 2), 9, 0);

    $semua = app(HrisPerhatianService::class)->untuk(hrisMe('u-arif'), $telat);
    $item = collect($semua)->firstWhere('kode', 'roster_bulan_depan');
    expect($item)->not->toBeNull()
        ->and($item['pesan'])->toBe("Lewat tenggat {$ringkas['tenggat']} {$bar['persen']}% terisi.")
        ->and($item['tingkat'])->toBe('penting');
});

it('pengingat roster menyembunyikan divisi selesai, divisi lain tetap tampil', function () {
    matriksDuaKepala();
    app(HrisRosterKelengkapanService::class)->tandai('2026-11', matriksDivisi('bar')->id, true, null, 'u-arif', 'Arif');
    $ringkas = app(HrisRosterKelengkapanService::class)->ringkasan('2026-11', ['bar', 'kitchen']);
    $pagi = hrisMs(2026, 10, 20, 9, 0);

    $semua = app(HrisPerhatianService::class)->untuk(hrisMe('u-arif'), $pagi);
    $kode = array_column(array_filter($semua, fn ($i) => $i['kode'] === 'roster_bulan_depan'), 'layar');
    sort($kode);
    expect($kode)->toBe(['/kelola/roster?bulan=2026-11&divisi=kitchen']);
});

it('simpan yang mengubah menghapus selesai, tanpa ubahan mempertahankannya', function () {
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    $barId = matriksDivisi('bar')->id;
    $sel = [['u' => 'u-yuzaalfarel', 'd' => '2026-11-03', 't' => 'PAGI', 'm' => '08:00', 's' => '17:00']];

    app(HrisRosterKelengkapanService::class)->tandai('2026-11', $barId, true, null, 'u-arif', 'Arif');
    app(HrisRosterService::class)->simpan(null, $sel, [], 'HR');
    expect(HrisRosterStatus::query()->where('bulan', '2026-11')->where('divisi_id', $barId)->value('selesai_at'))->toBeNull();

    app(HrisRosterKelengkapanService::class)->tandai('2026-11', $barId, true, null, 'u-arif', 'Arif');
    app(HrisRosterService::class)->simpan(null, $sel, [], 'HR');
    expect(HrisRosterStatus::query()->where('bulan', '2026-11')->where('divisi_id', $barId)->value('selesai_at'))->not->toBeNull();
});

it('peringatan bulan berbunyi beruntun dan jeda dengan batas aturan', function () {
    app(HrisDivisiService::class)->list(false);
    app(HrisImporKaryawanService::class)->impor('test');
    [$rajin, $bergap] = array_slice(matriksDuaKruBar(), 0, 2);
    $isi = [];
    for ($d = 1; $d <= 7; $d++) {
        $isi[] = ['u' => $rajin, 'd' => sprintf('2026-11-%02d', $d), 't' => 'PAGI', 'm' => '08:00', 's' => '17:00'];
    }
    $isi[] = ['u' => $bergap, 'd' => '2026-11-10', 't' => 'PAGI', 'm' => '08:00', 's' => '17:00'];
    $isi[] = ['u' => $bergap, 'd' => '2026-11-11', 't' => 'PAGI', 'm' => '00:00', 's' => '08:00'];
    app(HrisRosterService::class)->simpan(null, $isi, [], 'HR');

    $aturan = app(HrisRosterService::class)->aturan();
    $peringatan = app(HrisRosterService::class)->peringatanBulan('2026-11', 'bar');
    expect($peringatan)->toContain(matriksNama($rajin).": 7 hari masuk beruntun tanpa libur (batas {$aturan['maksBeruntun']}).")
        ->and($peringatan)->toContain(matriksNama($bergap).": jeda antar shift hanya 7 jam (batas {$aturan['jedaMin']}).");
});
