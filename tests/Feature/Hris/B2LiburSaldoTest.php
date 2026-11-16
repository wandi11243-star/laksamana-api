<?php

use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisAttendanceService;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\JsonDoc;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * K2: a scheduled day off inside a CUTI/PH range does not charge the balance
 * and its OFF cell survives approval and cancellation. Roster date range is
 * October 2026, where Sunday the 18th is off.
 */

/** A fresh October crew member with every Mon–Sat worked and Sunday 18 OFF. */
function liburKru(string $nama): string
{
    hrisSettings();
    hrisMakeHr('u-admin');

    $uid = (string) app(AccountService::class)->saveUserCore(['name' => $nama, 'pin' => '1234'])['id'];
    $div = HrisDivisi::query()->firstOrCreate(
        ['kode' => 'uji-libur'],
        ['nama' => 'Bar Libur Uji', 'jenis' => 'shift', 'urutan' => 91, 'aktif' => true],
    );
    HrisKaryawan::query()->create([
        'user_id' => $uid, 'divisi_id' => $div->id, 'status_kerja' => 'TETAP',
        'tanggal_gabung' => '2025-01-01',
    ]);
    // Approval writes Jadwal as the head of the requester's division, so the
    // fresh user is placed in the real bar division (headed by u-arif).
    $jadwal = app(JadwalService::class);
    $set = JsonDoc::toArray($jadwal->setting());
    $set['divOverride'] = (is_array($set['divOverride'] ?? null) ? $set['divOverride'] : []) + [$uid => 'bar'];
    $jadwal->saveSetting($set, 'test');
    foreach (Skenario::hariKerjaBulan() as $d) {
        hrisPlantShift($uid, $d, 'PAGI', '08:00', '17:00');
    }
    hrisPlantShift($uid, '2026-10-18', 'OFF', '', '');
    app(HrisBalanceService::class)->adjust('test', $uid, 'CUTI', 10, 'Saldo uji');
    app(HrisBalanceService::class)->adjust('test', $uid, 'PH', 5, 'Saldo uji');

    return $uid;
}

/** File a request through the service (B2RequestTest's helper is not loaded here). */
function liburAjukan(array $me, array $in): HrisPengajuan
{
    return app(HrisRequestService::class)->create($me, $in);
}

/** Approve through both legacy steps (bar head first, then HR). */
function liburPutuskan(HrisPengajuan $req): HrisPengajuan
{
    $svc = app(HrisRequestService::class);
    $svc->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok');

    return $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'acc')->fresh();
}

function liburSel(string $uid, string $dari, string $sampai): array
{
    $rows = app(JadwalService::class)->shiftRange($uid, $dari, $sampai)['rows'] ?? [];
    usort($rows, static fn ($a, $b) => strcmp((string) $a['d'], (string) $b['d']));

    return array_column($rows, 't', 'd');
}

it('does not charge a leave day that falls on a scheduled day off', function () {
    $uid = liburKru('Kru Libur Satu');

    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-10-17', 'sampai' => '2026-10-19', 'alasan' => 'Keluarga']);
    expect((int) $req->hari)->toBe(3)->and((int) $req->hari_saldo)->toBe(2);

    $row = liburPutuskan($req);
    expect((int) $row->hari_saldo)->toBe(2)
        ->and(app(HrisBalanceService::class)->saldo($uid, 'CUTI'))->toBe(8);
    expect(liburSel($uid, '2026-10-17', '2026-10-19'))
        ->toBe(['2026-10-17' => 'CUTI', '2026-10-18' => 'OFF', '2026-10-19' => 'CUTI']);

    $b = collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])->firstWhere('user_id', $uid);
    expect($b['total']['cuti'])->toBe(2)
        ->and($b['total']['libur'])->toBe(1)
        ->and(HrisRekapAbsensiService::ringkasTotal($b['total'])['hari_kerja'])->toBe(27);
});

it('refunds only the charged days and keeps the day off when cancelled', function () {
    $uid = liburKru('Kru Libur Dua');
    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-10-17', 'sampai' => '2026-10-19', 'alasan' => 'Keluarga']);
    $row = liburPutuskan($req);

    $batal = app(HrisRequestService::class)->cancel(hrisMe('u-admin'), $row);

    expect($batal->status)->toBe(HrisPengajuan::DIBATALKAN)
        ->and(app(HrisBalanceService::class)->saldo($uid, 'CUTI'))->toBe(10);
    expect(liburSel($uid, '2026-10-17', '2026-10-19'))->toBe(['2026-10-18' => 'OFF']);
});

it('deletes only cells that still carry the request code', function () {
    $uid = liburKru('Kru Libur Tiga');
    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-10-17', 'sampai' => '2026-10-19', 'alasan' => 'Keluarga']);
    $row = liburPutuskan($req);

    // Someone edits Monday's cell after approval; cancelling must not erase it.
    hrisPlantShift($uid, '2026-10-19', 'PAGI', '08:00', '17:00');
    app(HrisRequestService::class)->cancel(hrisMe('u-admin'), $row);

    expect(liburSel($uid, '2026-10-17', '2026-10-19'))
        ->toBe(['2026-10-18' => 'OFF', '2026-10-19' => 'PAGI'])
        ->and(app(HrisBalanceService::class)->saldo($uid, 'CUTI'))->toBe(10);
});

it('charges a date without a roster row as a working day', function () {
    $uid = liburKru('Kru Libur Empat');
    // No November roster: a not-yet-filled month must not become free leave.
    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-11-10', 'sampai' => '2026-11-11', 'alasan' => 'Keluarga']);
    expect((int) $req->hari_saldo)->toBe(2);

    liburPutuskan($req);

    expect(app(HrisBalanceService::class)->saldo($uid, 'CUTI'))->toBe(8);
    expect(liburSel($uid, '2026-11-10', '2026-11-11'))
        ->toBe(['2026-11-10' => 'CUTI', '2026-11-11' => 'CUTI']);
});

it('rejects a request whose dates are all days off', function () {
    $uid = liburKru('Kru Libur Lima');
    $t = hrisToken($uid);
    $h = ['Authorization' => 'Bearer '.$t];

    foreach (['CUTI', 'PH'] as $jenis) {
        test()->postJson('/api/v1/hris/requests',
            ['jenis' => $jenis, 'dari' => '2026-10-18', 'sampai' => '2026-10-18', 'alasan' => 'Libur'], $h)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'semua_hari_libur')
            ->assertJsonPath('error.message', 'Semua tanggal yang dipilih adalah hari libur.');
    }
    expect(HrisPengajuan::query()->where('user_id', $uid)->count())->toBe(0);
});

it('keeps an approved PH day as PH in the recap', function () {
    $uid = liburKru('Kru Libur Enam');
    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'PH', 'dari' => '2026-10-20', 'sampai' => '2026-10-20', 'alasan' => 'Ganti libur']);
    expect((int) $req->hari_saldo)->toBe(1);

    liburPutuskan($req);

    expect(app(HrisBalanceService::class)->saldo($uid, 'PH'))->toBe(4);
    expect(liburSel($uid, '2026-10-20', '2026-10-20'))->toBe(['2026-10-20' => 'OFF']);
    $b = collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])->firstWhere('user_id', $uid);
    expect($b['total']['ph'])->toBe(1)->and($b['total']['libur'])->toBe(1);
});

it('pays only the charged PH days in the recap, not a day off inside the span', function () {
    $uid = liburKru('Kru Libur PH Rekap');
    hrisPlantShift($uid, '2026-10-20', 'OFF', '', '');

    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'PH', 'dari' => '2026-10-19', 'sampai' => '2026-10-21', 'alasan' => 'Ganti libur']);
    expect((int) $req->hari)->toBe(3)->and((int) $req->hari_saldo)->toBe(2);
    $row = liburPutuskan($req);

    $b = collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])->firstWhere('user_id', $uid);
    expect((int) $row->hari_saldo)->toBe(2)
        ->and(app(HrisBalanceService::class)->saldo($uid, 'PH'))->toBe(3)
        ->and($b['hari']['2026-10-19']['status'])->toBe('PH')
        ->and($b['hari']['2026-10-20']['status'])->toBe('LIBUR')
        ->and($b['hari']['2026-10-21']['status'])->toBe('PH')
        ->and($b['total']['ph'])->toBe(2)
        ->and(HrisRekapAbsensiService::ringkasTotal($b['total'])['ph'])->toBe(2);
});

it('shows a calendar holiday inside a PH span as LIBUR for an office division', function () {
    $uid = liburKru('Kru Libur PH Kantor');
    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'kantor']);
    hrisHoliday('2026-10-20');

    $req = liburAjukan(hrisMe($uid),
        ['jenis' => 'PH', 'dari' => '2026-10-19', 'sampai' => '2026-10-21', 'alasan' => 'Ganti libur']);
    expect((int) $req->hari_saldo)->toBe(2);
    liburPutuskan($req);

    $b = collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])->firstWhere('user_id', $uid);
    expect($b['hari']['2026-10-19']['status'])->toBe('PH')
        ->and($b['hari']['2026-10-20']['status'])->toBe('LIBUR')
        ->and($b['hari']['2026-10-21']['status'])->toBe('PH')
        ->and($b['total']['ph'])->toBe(2);
});

it('previews a request exactly as filing would charge it (shift crew)', function () {
    $uid = liburKru('Kru Preview Shift');
    hrisHoliday('2026-10-20');
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];

    // A holiday that is a working shift day is charged for shift crew; only the roster OFF is not.
    $p = test()->getJson('/api/v1/hris/requests/preview?jenis=CUTI&dari=2026-10-17&sampai=2026-10-20', $h)
        ->assertOk()->json('data');
    expect($p)->toBe(['hari' => 4, 'hari_saldo' => 3, 'tanggal_libur' => ['2026-10-18'], 'saldo' => 10, 'cukup' => true]);

    $filed = test()->postJson('/api/v1/hris/requests',
        ['jenis' => 'CUTI', 'dari' => '2026-10-17', 'sampai' => '2026-10-20', 'alasan' => 'Keluarga'], $h)
        ->assertCreated()->json('data');
    expect($filed['hari_saldo'])->toBe($p['hari_saldo'])->and($filed['hari'])->toBe($p['hari']);
});

it('previews with sampai defaulting to dari, IZIN without a balance, and flags a short balance', function () {
    $uid = liburKru('Kru Preview Dua');
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];

    expect(test()->getJson('/api/v1/hris/requests/preview?jenis=PH&dari=2026-10-19', $h)->assertOk()->json('data'))
        ->toBe(['hari' => 1, 'hari_saldo' => 1, 'tanggal_libur' => [], 'saldo' => 5, 'cukup' => true]);
    expect(test()->getJson('/api/v1/hris/requests/preview?jenis=IZIN&dari=2026-10-19', $h)->assertOk()->json('data'))
        ->toBe(['hari' => 1, 'hari_saldo' => 1, 'tanggal_libur' => [], 'saldo' => null, 'cukup' => true]);
    $p = test()->getJson('/api/v1/hris/requests/preview?jenis=CUTI&dari=2026-10-01&sampai=2026-10-16', $h)
        ->assertOk()->json('data');
    expect($p['hari_saldo'])->toBeGreaterThan(10)->and($p['saldo'])->toBe(10)->and($p['cukup'])->toBeFalse();
});

it('previews all-days-off as 200 with cukup false and rejects bad input with 422', function () {
    $uid = liburKru('Kru Preview Tiga');
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];

    expect(test()->getJson('/api/v1/hris/requests/preview?jenis=CUTI&dari=2026-10-18', $h)->assertOk()->json('data'))
        ->toBe(['hari' => 1, 'hari_saldo' => 0, 'tanggal_libur' => ['2026-10-18'], 'saldo' => 10, 'cukup' => false]);
    test()->getJson('/api/v1/hris/requests/preview?jenis=CUTI&dari=2026-10-01&sampai=2026-11-15', $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    test()->getJson('/api/v1/hris/requests/preview?jenis=LAIN&dari=2026-10-01', $h)->assertStatus(422);
    test()->getJson('/api/v1/hris/requests/preview?jenis=CUTI', $h)->assertStatus(422);
});

it('does not charge a calendar holiday in the preview for an office division', function () {
    $uid = liburKru('Kru Preview Kantor');
    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'kantor']);
    hrisHoliday('2026-10-20');
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];

    expect(test()->getJson('/api/v1/hris/requests/preview?jenis=PH&dari=2026-10-19&sampai=2026-10-21', $h)
        ->assertOk()->json('data'))
        ->toBe(['hari' => 3, 'hari_saldo' => 2, 'tanggal_libur' => ['2026-10-20'], 'saldo' => 5, 'cukup' => true]);
});

it('does not charge a CUTI_BERSAMA day in the preview for office staff, but charges it for shift crew', function () {
    $uid = liburKru('Kru Cuti Bersama');
    hrisHoliday('2026-10-20', 'Cuti bersama uji', 'CUTI_BERSAMA');
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];
    $url = '/api/v1/hris/requests/preview?jenis=CUTI&dari=2026-10-19&sampai=2026-10-21';

    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'shift']);
    expect(test()->getJson($url, $h)->assertOk()->json('data'))
        ->toBe(['hari' => 3, 'hari_saldo' => 3, 'tanggal_libur' => [], 'saldo' => 10, 'cukup' => true]);

    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'kantor']);
    expect(test()->getJson($url, $h)->assertOk()->json('data'))
        ->toBe(['hari' => 3, 'hari_saldo' => 2, 'tanggal_libur' => ['2026-10-20'], 'saldo' => 10, 'cukup' => true]);
});

it('treats CUTI_BERSAMA as libur-umum in Riwayat for office staff only', function () {
    $uid = liburKru('Kru Riwayat Cuti Bersama');
    hrisHoliday('2026-10-20', 'Cuti bersama uji', 'CUTI_BERSAMA');
    $svc = app(HrisAttendanceService::class);
    $day = fn () => collect($svc->riwayat($uid, '2026-10')['hari'])->firstWhere('tanggal', '2026-10-20');

    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'shift']);
    expect($day()['jenis'])->toBe('absen')->and($day()['kalender'])->toBeNull();

    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'kantor']);
    expect($day()['jenis'])->toBe('libur-umum')->and($day()['kalender']['jenis'])->toBe('CUTI_BERSAMA');
});

it('keeps CUTI_BERSAMA as LIBUR in the rekap for office staff and a workday for shift crew', function () {
    $uid = liburKru('Kru Rekap Cuti Bersama');
    hrisHoliday('2026-10-20', 'Cuti bersama uji', 'CUTI_BERSAMA');
    $st = fn () => collect(app(HrisRekapAbsensiService::class)->rekap('2026-10')['baris'])
        ->firstWhere('user_id', $uid)['hari']['2026-10-20']['status'];

    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'shift']);
    expect($st())->toBe('ALFA');
    HrisDivisi::query()->where('kode', 'uji-libur')->update(['jenis' => 'kantor']);
    expect($st())->toBe('LIBUR');
});
