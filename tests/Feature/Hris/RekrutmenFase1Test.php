<?php

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisRekrutmenService;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/helpers.php';

/*
 * Recruitment phase 1 (ADR-0013): Permintaan Tenaga with a configurable
 * approver, draft Lowongan, and cost kept away from Kepala Divisi. One HTTP
 * identity per test, so the other actors go through the service.
 */

function rekrutmen(): HrisRekrutmenService
{
    return app(HrisRekrutmenService::class);
}

function permintaanBar(array $over = []): HrisPermintaanTenaga
{
    return rekrutmen()->buatPermintaan(hrisMe('u-arif'), $over + [
        'divisi' => 'bar', 'posisi' => 'Barista', 'jumlah' => 3, 'alasan' => 'Shift malam kurang',
    ]);
}

function putus(string $uid, HrisPermintaanTenaga $row, array $in): HrisPermintaanTenaga
{
    $row = $row->fresh();

    return rekrutmen()->putusPermintaan(hrisMe($uid), $row, $in + ['berubah' => (int) $row->version]);
}

it('makes a draft vacancy straight away when no approver is set', function () {
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI', 'jumlah_final' => 2,
        'alasan_ubah' => 'Dua dulu', 'biaya_per_orang' => 3500000]);

    expect($row->status)->toBe('DISETUJUI')->and((int) $row->jumlah_final)->toBe(2);
    $low = HrisLowongan::query()->where('permintaan_id', $row->id)->firstOrFail();
    expect($low->status)->toBe('DRAF')->and((int) $low->jumlah)->toBe(2)
        ->and((int) $low->biaya_per_orang)->toBe(3500000)->and($low->divisi)->toBe('bar');
});

it('waits for a named approver and refuses HR not on the list', function () {
    hrisSettings(['rekrutmenPenyetuju' => ['u-mella']]);
    hrisMakeHr('u-dwipa');
    $row = putus('u-dwipa', permintaanBar(), ['status' => 'DISETUJUI']);
    expect($row->status)->toBe('MENUNGGU_SETUJU')
        ->and(HrisLowongan::query()->where('permintaan_id', $row->id)->exists())->toBeFalse();

    $e = hrisError(fn () => putus('u-dwipa', $row, ['status' => 'DISETUJUI']));
    expect($e->status)->toBe(403);

    $row = putus('u-mella', $row, ['status' => 'DISETUJUI']);
    expect($row->status)->toBe('DISETUJUI')
        ->and(HrisLowongan::query()->where('permintaan_id', $row->id)->exists())->toBeTrue();
});

it('lets a superadmin stand in for the approver', function () {
    hrisSettings(['rekrutmenPenyetuju' => ['u-mella']]);
    hrisMakeHr('u-dwipa');
    $row = putus('u-dwipa', permintaanBar(), ['status' => 'DISETUJUI']);
    expect(app(OfficeAccess::class)->isSuperadmin('u-admin'))->toBeTrue();

    expect(putus('u-admin', $row, ['status' => 'DISETUJUI'])->status)->toBe('DISETUJUI');
});

it('refuses an approver changing number or cost', function () {
    hrisSettings(['rekrutmenPenyetuju' => ['u-mella']]);
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI']);

    $e = hrisError(fn () => putus('u-mella', $row, ['status' => 'DISETUJUI', 'jumlah_final' => 1, 'alasan_ubah' => 'x']));
    expect($e->status)->toBe(422);
});

it('keeps a head to their own division', function () {
    $e = hrisError(fn () => rekrutmen()->buatPermintaan(hrisMe('u-arif'),
        ['divisi' => 'kitchen', 'posisi' => 'Cook', 'alasan' => 'Butuh']));
    expect($e->status)->toBe(403);
});

it('offers a head the division they lead, by the code requests store', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    $r = test()->getJson('/api/v1/hris/permintaan/divisi', $h)->assertOk()->json('data');

    expect(array_column($r, 'id'))->toBe(['bar']);
});

it('never sends cost to a head', function () {
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI', 'biaya_per_orang' => 3500000]);

    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    $r = test()->getJson('/api/v1/hris/permintaan', $h)->assertOk()->json('data');
    $baris = collect($r)->firstWhere('id', $row->id);

    expect($baris)->not->toBeNull()->and($baris)->not->toHaveKey('biaya_per_orang')
        ->and(json_encode($r))->not->toContain('3500000');
});

it('shows a head when the vacancy is published', function () {
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI']);
    $low = HrisLowongan::query()->where('permintaan_id', $row->id)->firstOrFail();
    rekrutmen()->terbitkan(hrisMe('u-admin'), $low, ['berubah' => (int) $low->version]);

    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];
    $r = test()->getJson('/api/v1/hris/permintaan', $h)->assertOk()->json('data');

    expect(collect($r)->firstWhere('id', $row->id)['lowongan_status'])->toBe('BUKA');
});

it('shows cost to an approver', function () {
    hrisSettings(['rekrutmenPenyetuju' => ['u-dwipa']]);
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI', 'biaya_per_orang' => 3500000]);

    $h = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $r = test()->getJson('/api/v1/hris/permintaan?sebagai=penyetuju', $h)->assertOk()->json('data');

    expect(collect($r)->firstWhere('id', $row->id)['biaya_per_orang'])->toBe(3500000);
});

it('needs a reason to change the number', function () {
    hrisMakeHr('u-admin');
    $e = hrisError(fn () => putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI', 'jumlah_final' => 2]));

    expect($e->status)->toBe(422);
});

it('makes one vacancy from a repeated approval and refuses a stale tab', function () {
    hrisMakeHr('u-admin');
    $req = permintaanBar();
    $lama = (int) $req->version;
    $row = putus('u-admin', $req, ['status' => 'DISETUJUI']);

    $e = hrisError(fn () => rekrutmen()->putusPermintaan(hrisMe('u-admin'), $row, ['status' => 'DISETUJUI', 'berubah' => $lama]));
    expect($e->status)->toBe(409);
    $e = hrisError(fn () => putus('u-admin', $row, ['status' => 'DISETUJUI']));
    expect($e->status)->toBe(409)
        ->and(HrisLowongan::query()->where('permintaan_id', $row->id)->count())->toBe(1);
});

it('holds a vacancy HR opens itself to the approver rule', function () {
    hrisSettings(['rekrutmenPenyetuju' => ['u-mella']]);
    hrisMakeHr('u-admin');
    $out = rekrutmen()->bukaSendiri(hrisMe('u-admin'), ['divisi' => 'bar', 'posisi' => 'Staf', 'jumlah' => 1,
        'jenis_kerja' => 'KARYAWAN', 'alasan' => 'Butuh', 'biaya_per_orang' => 4500000]);

    expect($out['permintaan']['status'])->toBe('MENUNGGU_SETUJU')->and($out['lowongan'])->toBeNull();
});

it('gives a draft at once when HR opens a vacancy with no approver', function () {
    hrisMakeHr('u-admin');
    $out = rekrutmen()->bukaSendiri(hrisMe('u-admin'), ['divisi' => 'bar', 'posisi' => 'Steward', 'jumlah' => 4,
        'jenis_kerja' => 'PEKERJA_HARIAN', 'alasan' => 'Butuh']);

    expect($out['permintaan']['status'])->toBe('DISETUJUI')
        ->and($out['lowongan']['status'])->toBe('DRAF')
        ->and($out['lowongan']['jenis_kerja'])->toBe('PEKERJA_HARIAN');
});

it('returns, resends and approves with an audit trail', function () {
    hrisMakeHr('u-admin');
    $req = permintaanBar();
    $e = hrisError(fn () => putus('u-admin', $req, ['status' => 'DIKEMBALIKAN']));
    expect($e->status)->toBe(422);

    $row = putus('u-admin', $req, ['status' => 'DIKEMBALIKAN', 'nota' => 'Tulis yang digantikan']);
    expect($row->status)->toBe('DIKEMBALIKAN');

    $row = rekrutmen()->ubahPermintaan(hrisMe('u-arif'), $row, ['alasan' => 'Menggantikan Budi', 'berubah' => (int) $row->version]);
    $row = rekrutmen()->kirimUlang(hrisMe('u-arif'), $row, ['berubah' => (int) $row->version]);
    expect($row->status)->toBe('MENUNGGU_HR')->and($row->alasan)->toBe('Menggantikan Budi');

    $row = putus('u-admin', $row, ['status' => 'DISETUJUI', 'jumlah_final' => 2, 'alasan_ubah' => 'Dua dulu', 'biaya_per_orang' => 3000000]);
    expect($row->status)->toBe('DISETUJUI');

    $audit = DB::connection('core')->table('hris_audit')->where('ref_id', $row->id)->pluck('aksi')->all();
    expect($audit)->toContain('permintaan_dibuat', 'permintaan_dikirim_ulang', 'permintaan_diputus');
});

it('keeps a draft out of the open list until published', function () {
    hrisMakeHr('u-admin');
    $row = putus('u-admin', permintaanBar(), ['status' => 'DISETUJUI']);
    $low = HrisLowongan::query()->where('permintaan_id', $row->id)->firstOrFail();
    expect(array_column(rekrutmen()->daftarLowongan(false), 'id'))->not->toContain($low->id)
        ->and(array_column(rekrutmen()->daftarLowongan(true), 'id'))->toContain($low->id);

    $terbit = rekrutmen()->terbitkan(hrisMe('u-admin'), $low, ['berubah' => (int) $low->version]);
    expect($terbit->status)->toBe('BUKA')->and($terbit->terbit_oleh)->not->toBe('')
        ->and(array_column(rekrutmen()->daftarLowongan(false), 'id'))->toContain($low->id);
});

it('refuses crew on the vacancy list', function () {
    test()->getJson('/api/v1/hris/lowongan', ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertStatus(403);
});

it('refuses a head on the vacancy list', function () {
    test()->getJson('/api/v1/hris/lowongan', ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertStatus(403);
});

it('refuses HR outside module admins changing the approver setting', function () {
    hrisSettings(['hr' => ['u-mella']]);
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenPenyetuju' => ['u-mella']]],
        ['Authorization' => 'Bearer '.hrisToken('u-mella')])->assertStatus(403);
});

it('lets a module admin change the approver setting', function () {
    hrisMakeHr('u-admin');
    test()->putJson('/api/v1/hris/settings', ['data' => ['rekrutmenPenyetuju' => ['u-mella']]],
        ['Authorization' => 'Bearer '.hrisToken('u-admin')])->assertOk();
});
